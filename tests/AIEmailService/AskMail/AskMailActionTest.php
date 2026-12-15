<?php

declare(strict_types=1);

namespace HercegDoo\AIComposePlugin\Tests\AIEmailService\AskMail;

use HercegDoo\AIComposePlugin\Actions\Mail\AskMailAction;
use HercegDoo\AIComposePlugin\AIEmailService\AskMail\AnswerService;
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
