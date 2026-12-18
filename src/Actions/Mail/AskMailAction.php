<?php

declare(strict_types=1);

namespace HercegDoo\AIComposePlugin\Actions\Mail;

use HercegDoo\AIComposePlugin\Actions\AbstractAction;
use HercegDoo\AIComposePlugin\AIEmailService\AskMail\AnswerService;
use HercegDoo\AIComposePlugin\AIEmailService\AskMail\InvalidAnswerException;
use HercegDoo\AIComposePlugin\AIEmailService\AskMail\RoundcubeFtsSearch;
use HercegDoo\AIComposePlugin\AIEmailService\AskMail\SearchGateway;
use HercegDoo\AIComposePlugin\AIEmailService\AskMail\SourceResolver;
use HercegDoo\AIComposePlugin\AIEmailService\Exceptions\ProviderException;
use HercegDoo\AIComposePlugin\AIEmailService\Request;
use HercegDoo\AIComposePlugin\AIEmailService\Summary\SummaryProviderFactory;

final class AskMailAction extends AbstractAction
{
    /** Mails given to the answer model: room for several conversations. */
    private const MAX_SOURCES = 20;

    /** Ollama runs models with a 4096-token context by default, which fits about 8 mails. */
    private const MAX_SOURCES_OLLAMA = 8;

    /** Seconds to wait for the answer provider, unless aiAskMailConfig['answerTimeout'] says otherwise. */
    private const ANSWER_TIMEOUT = 60;

    /**
     * Allowed answerTimeout range: below 10 s no model answers. Roundcube's browser requests stop
     * after 180 s, and that time also covers the mail search, so the answer gets at most 150 s.
     */
    private const ANSWER_TIMEOUT_MIN = 10;

    private const ANSWER_TIMEOUT_MAX = 150;

    /** Longest question accepted; the browser field has the same maxLength. */
    private const MAX_QUESTION_LENGTH = 1000;

    /**
     * Seconds to wait for the answer provider: answerTimeout from aiAskMailConfig, kept between
     * 10 and 150. A missing or non-integer value gives the default of 60.
     *
     * @param array<mixed> $config aiAskMailConfig
     */
    public static function answerTimeout(array $config): int
    {
        $timeout = $config['answerTimeout'] ?? null;
        if (!\is_int($timeout)) {
            return self::ANSWER_TIMEOUT;
        }

        return max(self::ANSWER_TIMEOUT_MIN, min(self::ANSWER_TIMEOUT_MAX, $timeout));
    }

    /**
     * Why a question cannot be asked, as a reason code the browser turns into a message;
     * null when the question is fine. Expects the trimmed question.
     */
    public static function questionError(string $question): ?string
    {
        if ($question === '') {
            return 'question_empty';
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $question)) {
            return 'question_invalid';
        }
        if (!mb_check_encoding($question, 'UTF-8')) {
            return 'question_invalid';
        }
        // Characters, not bytes, like the browser's maxLength: "č" is one character but two bytes.
        if (mb_strlen($question, 'UTF-8') > self::MAX_QUESTION_LENGTH) {
            return 'question_too_long';
        }

        return null;
    }

    /**
     * A short reason code for the log, such as timeout, http_429, bad_json or missing_key.
     * It never contains the question, mail data, or a provider's message.
     */
    public static function failureReason(\Throwable $error): string
    {
        if ($error instanceof ProviderException) {
            return $error->getReason();
        }
        if ($error instanceof InvalidAnswerException) {
            return 'bad_json';
        }

        return 'internal_error';
    }

    /** @phpstan-param mixed $provider the aiSummaryProvider setting */
    public static function sourceLimit($provider): int
    {
        return $provider === 'Ollama' ? self::MAX_SOURCES_OLLAMA : self::MAX_SOURCES;
    }

    /**
     * What to show when the model asks for a clearer question; null means go on with the answer.
     * Two or more cited conversations: list them (verified mails only) and drop any answer text.
     * Fewer and no answer: show the verified mails. Fewer with an answer: null, so a cited answer
     * is shown normally.
     *
     * @param array{answer: string, citations: array<int, int>, needsClarification: bool} $answer
     * @param array<int, array<string, mixed>>                                            $ordered sources from markConversations(), as numbered in the prompt
     * @param array<int, array<string, mixed>>                                            $sources the verified sources, for the fallback list
     *
     * @return null|array{status: string, sources: array<int, array<string, mixed>>}
     */
    public static function clarification(array $answer, array $ordered, array $sources): ?array
    {
        if (!$answer['needsClarification']) {
            return null;
        }
        $options = AnswerService::clarifyOptions($ordered, $answer['citations']);
        if (\count($options) >= 2) {
            return ['status' => 'clarify', 'sources' => $options];
        }

        return $answer['answer'] === '' ? ['status' => 'sources', 'sources' => $sources] : null;
    }

    protected function handler(): void
    {
        header('Content-Type: application/json; charset=UTF-8');
        try {
            // Expected problems get a reason code, so the browser can say what is wrong.
            if ($this->rcmail->config->get('aiAskMailEnabled', false) !== true
                || ($this->rcmail->user->get_prefs()['aicDefaults']['pluginVisibility'] ?? 'show') !== 'show') {
                echo json_encode(['status' => 'error', 'reason' => 'disabled']);

                return;
            }
            $question = trim(Request::postString('question') ?? '');
            $problem = self::questionError($question);
            if ($problem !== null) {
                echo json_encode(['status' => 'error', 'reason' => $problem]);

                return;
            }
            $config = $this->rcmail->config->get('aiAskMailConfig', []);
            if (!\is_array($config) || !SearchGateway::isConfigured($config)) {
                echo json_encode(['status' => 'error', 'reason' => 'not_configured']);

                return;
            }
            $search = new SearchGateway($config);
            $owner = (int) $this->rcmail->user->ID;
            $fullText = new RoundcubeFtsSearch($this->rcmail);
            $matches = $search->search($owner, $question, static fn (): array => $fullText->search($question));
            if ($matches['failed'] !== []) {
                error_log('AIComposePlugin Ask Mail search failed: reason=' . implode(',', $matches['failed']));
            }
            if ($matches['mode'] === 'unavailable') {
                echo json_encode(['status' => 'error', 'reason' => 'search_unavailable']);

                return;
            }
            try {
                $progress = $search->progress($owner);
            } catch (\Throwable $error) {
                // null tells the browser the index status is unknown, not that nothing is indexed.
                $progress = null;
            }
            $limit = self::sourceLimit($this->rcmail->config->get('aiSummaryProvider', 'OpenAI'));
            $sources = (new SourceResolver(
                $this->rcmail,
                \is_string($config['tikaUrl'] ?? null) ? $config['tikaUrl'] : '',
                \is_int($config['maxMessageBytes'] ?? null) ? $config['maxMessageBytes'] : 31457280,
                \is_int($config['maxAttachmentBytes'] ?? null) ? $config['maxAttachmentBytes'] : 20971520
            ))->resolve($fullText->withConversations($matches['hits'], $limit), $question, $limit);
            if ($sources === []) {
                echo json_encode(['status' => 'empty', 'reason' => 'no_mail', 'sources' => [], 'progress' => $progress, 'mode' => $matches['mode']]);

                return;
            }
            // The fallback lists show these; server-only keys such as participants are removed.
            $browserSources = AnswerService::forBrowser($sources);
            $ownAddresses = array_values(array_filter(
                array_column($this->rcmail->user->list_emails(), 'email'),
                static fn ($email): bool => \is_string($email) && $email !== ''
            ));
            $sentFolder = $this->rcmail->config->get('sent_mbox', '');
            $ordered = AnswerService::markConversations(
                AnswerService::chronological($sources),
                $ownAddresses,
                \is_string($sentFolder) ? $sentFolder : ''
            );
            $names = AnswerService::questionNames($question, $ordered);
            if ($names['names'] !== [] && \count($names['missing']) === \count($names['names'])) {
                // Every name the question asks about is absent from the mails: an answer could only be a guess.
                echo json_encode(['status' => 'empty', 'reason' => 'no_evidence', 'sources' => [], 'progress' => $progress, 'mode' => $matches['mode']]);

                return;
            }
            try {
                [$provider, $providerConfig] = (new SummaryProviderFactory())->create($this->rcmail->config);
                $providerConfig['timeout'] = self::answerTimeout($config);
                $answer = (new AnswerService($provider, $providerConfig))->answer($question, $ordered, $names['missing']);
                $clarification = self::clarification($answer, $ordered, $browserSources);
                if ($clarification !== null) {
                    echo json_encode($clarification + ['progress' => $progress, 'mode' => $matches['mode']]);

                    return;
                }
                if ($answer['unverified']) {
                    // The model answered but cited no supplied mail: show the verified mails without the answer.
                    echo json_encode(['status' => 'sources', 'sources' => $browserSources, 'progress' => $progress, 'mode' => $matches['mode']]);

                    return;
                }
                if ($answer['answer'] === '') {
                    echo json_encode(['status' => 'empty', 'reason' => 'no_evidence', 'sources' => [], 'progress' => $progress, 'mode' => $matches['mode']]);

                    return;
                }
                $cited = AnswerService::citedSources($ordered, $answer['citations']);
                echo json_encode([
                    'status' => 'success',
                    'answer' => $answer['answer'],
                    'citations' => $cited['citations'],
                    'sources' => $cited['sources'],
                    'progress' => $progress,
                    'mode' => $matches['mode'],
                ]);
            } catch (\Throwable $error) {
                error_log('AIComposePlugin Ask Mail answer failed: reason=' . self::failureReason($error));
                echo json_encode(['status' => 'sources', 'sources' => $browserSources, 'progress' => $progress, 'mode' => $matches['mode']]);
            }
        } catch (\Throwable $error) {
            error_log('AIComposePlugin Ask Mail failed: reason=' . self::failureReason($error));
            echo json_encode(['status' => 'error']);
        }
    }
}
