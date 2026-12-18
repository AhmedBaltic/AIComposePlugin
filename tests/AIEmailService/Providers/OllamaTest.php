<?php

declare(strict_types=1);

namespace HercegDoo\AIComposePlugin\Tests\AIEmailService\Providers;

use Curl\Curl;
use HercegDoo\AIComposePlugin\AIEmailService\Debug\RequestLogger;
use HercegDoo\AIComposePlugin\AIEmailService\Exceptions\ProviderException;
use HercegDoo\AIComposePlugin\AIEmailService\Prompt\EmailPrompt;
use HercegDoo\AIComposePlugin\AIEmailService\Providers\Ollama;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class OllamaTest extends TestCase
{
    public function testTimeoutIsReportedAsTimeoutReason(): void
    {
        $curl = $this->createMock(Curl::class);
        $curl->error = true;
        $curl->curlError = true;
        $curl->curlErrorCode = \CURLE_OPERATION_TIMEDOUT;
        $curl->method('post')->willReturn(null);

        try {
            (new Ollama($curl))->complete(new EmailPrompt('System', 'User'), ['model' => 'qwen2.5:3b']);
            self::fail('Expected provider error');
        } catch (ProviderException $e) {
            self::assertSame('timeout', $e->getReason());
        }
    }

    public function testSendsSharedPromptToLocalChatApi(): void
    {
        $curl = $this->createMock(Curl::class);
        $curl->expects(self::once())->method('post')->with(
            'http://127.0.0.1:11434/api/chat',
            self::callback(static function (array $payload): bool {
                return $payload['model'] === 'multilingual-model'
                    && $payload['format'] === 'json'
                    && $payload['stream'] === false
                    && $payload['options']['num_predict'] === 4096
                    && $payload['messages'][0]['content'] === 'System summary instruction'
                    && $payload['messages'][1]['content'] === 'User email content';
            })
        )->willReturn((object) ['message' => (object) ['content' => '{"source_language":"German"}']]);

        $response = (new Ollama($curl))->complete(
            new EmailPrompt('System summary instruction', 'User email content'),
            ['model' => 'multilingual-model', 'maxTokens' => 4096]
        );

        self::assertSame('{"source_language":"German"}', $response);
    }

    public function testTimeoutComesFromConfigOrDefaultsTo60(): void
    {
        $timeouts = [];
        $curl = $this->getMockBuilder(Curl::class)->onlyMethods(['setOpts', 'post'])->getMock();
        $curl->method('setOpts')->willReturnCallback(static function (array $options) use (&$timeouts, $curl): Curl {
            $timeouts[] = $options[\CURLOPT_TIMEOUT] ?? null;

            return $curl;
        });
        $curl->method('post')->willReturn((object) ['message' => (object) ['content' => '{}']]);
        $prompt = new EmailPrompt('System', 'User');

        (new Ollama($curl))->complete($prompt, ['model' => 'test-model', 'timeout' => 180]);
        (new Ollama($curl))->complete($prompt, ['model' => 'test-model']);
        (new Ollama($curl))->complete($prompt, ['model' => 'test-model', 'timeout' => 'slow']);

        self::assertSame([180, 60, 60], $timeouts);
    }

    public function testRejectsMissingModel(): void
    {
        $this->expectException(ProviderException::class);
        (new Ollama())->complete(new EmailPrompt('System', 'User'), ['model' => '']);
    }

    public function testDebugLogRecordsOllamaTokenCounts(): void
    {
        $lines = [];
        $logger = new RequestLogger(true, '42', static function (string $line) use (&$lines): void {
            $lines[] = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
        });
        $curl = $this->createMock(Curl::class);
        $curl->method('post')->willReturn((object) [
            'message' => (object) ['content' => 'Private summary'],
            'prompt_eval_count' => 40,
            'eval_count' => 15,
            'done_reason' => 'stop',
        ]);

        $result = (new Ollama($curl, $logger))->complete(
            new EmailPrompt('System summary', 'Incoming email', 'summary'),
            ['model' => 'test-model']
        );

        self::assertSame('Private summary', $result);
        self::assertSame('summary', $lines[0]['operation']);
        self::assertSame(['prompt_tokens' => 40, 'completion_tokens' => 15, 'total_tokens' => 55], $lines[1]['usage']);
        self::assertStringNotContainsString('Private summary', json_encode($lines));
    }
}
