<?php

declare(strict_types=1);

namespace HercegDoo\AIComposePlugin\Tests\AIEmailService\AskMail;

use HercegDoo\AIComposePlugin\Actions\Mail\AskMailAction;
use HercegDoo\AIComposePlugin\AIEmailService\AskMail\AnswerService;
use HercegDoo\AIComposePlugin\AIEmailService\AskMail\InvalidAnswerException;
use HercegDoo\AIComposePlugin\AIEmailService\Exceptions\ProviderException;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class AskMailActionTest extends TestCase
{
    public function testOllamaGetsFewerSourcesThanHostedProviders(): void
    {
        self::assertSame(8, AskMailAction::sourceLimit('Ollama'));
        self::assertSame(20, AskMailAction::sourceLimit('OpenAI'));
        self::assertSame(20, AskMailAction::sourceLimit('Gemini'));
        self::assertSame(20, AskMailAction::sourceLimit(null));
    }

    public function testAnswerTimeoutDefaultsTo60AndStaysBetween10And150(): void
    {
        self::assertSame(60, AskMailAction::answerTimeout([]));
        self::assertSame(120, AskMailAction::answerTimeout(['answerTimeout' => 120]));
        self::assertSame(10, AskMailAction::answerTimeout(['answerTimeout' => 5]));
        self::assertSame(150, AskMailAction::answerTimeout(['answerTimeout' => 999]));
        self::assertSame(150, AskMailAction::answerTimeout(['answerTimeout' => 300]));
        self::assertSame(60, AskMailAction::answerTimeout(['answerTimeout' => '120']));
        self::assertSame(60, AskMailAction::answerTimeout(['answerTimeout' => null]));
    }

    public function testQuestionErrorGivesAReasonCodeForEachProblem(): void
    {
        self::assertSame('question_empty', AskMailAction::questionError(''));
        self::assertSame('question_invalid', AskMailAction::questionError("Budget\x00 2027"));
        self::assertSame('question_too_long', AskMailAction::questionError(str_repeat('a', 1001)));
        self::assertNull(AskMailAction::questionError(str_repeat('a', 1000)));
        self::assertNull(AskMailAction::questionError("What is the budget?\nAnd the deadline?"));
    }

    public function testQuestionLengthCountsCharactersNotBytes(): void
    {
        // 1000 characters but 2000 bytes: the browser field allows it, so the server must too.
        self::assertNull(AskMailAction::questionError(str_repeat('č', 1000)));
        self::assertSame('question_too_long', AskMailAction::questionError(str_repeat('č', 1001)));
        self::assertSame('question_invalid', AskMailAction::questionError("Budget \xC3\x28"));
    }

    public function testEveryErrorMessageHasAnEnglishAndBosnianLabel(): void
    {
        $keys = ['ai_ask_timeout', 'ai_ask_disabled', 'ai_ask_not_configured', 'ai_ask_question_empty',
            'ai_ask_question_invalid', 'ai_ask_question_too_long', 'ai_ask_search_unavailable', 'ai_ask_unavailable'];
        foreach (['en_US', 'bs_BA'] as $language) {
            $labels = [];
            require __DIR__ . '/../../../src/localization/labels/' . $language . '.inc';
            foreach ($keys as $key) {
                self::assertNotSame('', $labels[$key] ?? '', $language . ' ' . $key);
            }
        }
    }

    public function testFailureReasonIsAShortCodeWithoutMessageText(): void
    {
        self::assertSame('bad_json', AskMailAction::failureReason(new InvalidAnswerException('Invalid Ask Mail answer')));
        self::assertSame('timeout', AskMailAction::failureReason(new ProviderException('Ollama request failed', 'timeout')));
        self::assertSame('http_429', AskMailAction::failureReason(new ProviderException('APICurl: Too Many Requests', 'http_429')));
        self::assertSame('missing_key', AskMailAction::failureReason(new ProviderException('Invalid OpenAI configuration', 'missing_key')));
        self::assertSame('internal_error', AskMailAction::failureReason(new \RuntimeException('Question about alice@example.com')));
    }

    public function testNormalAnswerNeedsNoClarification(): void
    {
        self::assertNull(AskMailAction::clarification(self::answer('PostgreSQL', [1], false), self::ordered(), self::verified()));
    }

    public function testSeveralConversationsGiveClarifyListWithoutAnswerText(): void
    {
        $result = AskMailAction::clarification(self::answer('A guess about both.', [1, 2], true), self::ordered(), self::verified());

        self::assertNotNull($result);
        self::assertSame('clarify', $result['status']);
        self::assertSame(['Espresso machine offer', 'Chairs delivery'], array_column($result['sources'], 'subject'));
        self::assertStringNotContainsString('A guess', (string) json_encode($result));
        self::assertStringNotContainsString('1800', (string) json_encode($result));
    }

    public function testOneConversationWithoutAnswerFallsBackToVerifiedMails(): void
    {
        $result = AskMailAction::clarification(self::answer('', [1], true), self::ordered(), self::verified());

        self::assertSame(['status' => 'sources', 'sources' => self::verified()], $result);
        self::assertSame(['status' => 'sources', 'sources' => self::verified()], AskMailAction::clarification(self::answer('', [], true), self::ordered(), self::verified()));
    }

    public function testOneConversationWithCitedAnswerIsShownNormally(): void
    {
        self::assertNull(AskMailAction::clarification(self::answer('The machine costs 1800 EUR.', [1], true), self::ordered(), self::verified()));
    }

    /**
     * @param array<int, int> $citations
     *
     * @return array{answer: string, citations: array<int, int>, unverified: bool, needsClarification: bool}
     */
    private static function answer(string $text, array $citations, bool $clarify): array
    {
        return ['answer' => $text, 'citations' => $citations, 'unverified' => false, 'needsClarification' => $clarify];
    }

    /** @return array<int, array<string, mixed>> */
    private static function verified(): array
    {
        return [
            ['number' => 1, 'uid' => '11', 'mailbox' => 'INBOX', 'subject' => 'Espresso machine offer', 'date' => '2026-11-01', 'from' => 'h@example.com', 'filename' => '', 'excerpt' => 'Price 1800 EUR.'],
            ['number' => 2, 'uid' => '12', 'mailbox' => 'INBOX', 'subject' => 'Chairs delivery', 'date' => '2026-11-02', 'from' => 'p@example.com', 'filename' => '', 'excerpt' => 'Delivery on 8 January.'],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private static function ordered(): array
    {
        return AnswerService::markConversations(self::verified(), [], 'Sent');
    }
}
