<?php

declare(strict_types=1);

namespace HercegDoo\AIComposePlugin\Tests\AIEmailService\AskMail;

use HercegDoo\AIComposePlugin\AIEmailService\AskMail\RoundcubeFtsSearch;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class RoundcubeFtsSearchTest extends TestCase
{
    public function testCriteriaUsesOnlyQuotedWordsFromQuestion(): void
    {
        self::assertSame('TEXT "password" TEXT "client"', RoundcubeFtsSearch::criteria('What did the client say about password?'));
        self::assertSame('TEXT "password" TEXT "ALL"', RoundcubeFtsSearch::criteria('password" OR ALL'));
        self::assertSame('', RoundcubeFtsSearch::criteria('a?'));
    }

    public function testNamesComeBeforeLongerWords(): void
    {
        self::assertSame(
            ['Lindqvist', 'Bakery', 'charging', 'much'],
            RoundcubeFtsSearch::terms('How much are we charging Lindqvist Bakery?')
        );
        self::assertSame('TEXT "Lindqvist" TEXT "Bakery"', RoundcubeFtsSearch::criteria('How much are we charging Lindqvist Bakery?'));
    }

    public function testCapitalizedFirstWordIsNotTreatedAsName(): void
    {
        self::assertSame(['Kestrel', 'Agreements'], RoundcubeFtsSearch::terms('Agreements with Kestrel?'));
    }

    public function testCriteriaCanBeLimitedToTheMostSpecificWord(): void
    {
        self::assertSame('TEXT "Lindqvist"', RoundcubeFtsSearch::criteria('How much are we charging Lindqvist Bakery?', 1));
    }

    public function testSearchRetriesWithOneWordWhenBothWordsFindNothing(): void
    {
        $storage = new FtsSearchStorage(['INBOX' => ['TEXT "Lindqvist"' => [6, 7], 'TEXT "Bakery"' => [8, 9, 10]]]);

        $hits = $this->search($storage)->search('How much are we charging Lindqvist Bakery?');

        // Four word counts in INBOX and Sent come first; Trash is never searched.
        self::assertSame(
            ['TEXT "Lindqvist" TEXT "Bakery"', 'TEXT "Lindqvist" TEXT "Bakery"', 'TEXT "Lindqvist"', 'TEXT "Lindqvist"'],
            \array_slice($storage->searches, 8)
        );
        self::assertSame([7, 6], array_column($hits, 'uid_l'));
    }

    public function testSearchUsesTheTwoRarestWords(): void
    {
        $storage = new FtsSearchStorage([
            'INBOX' => [
                'TEXT "chairs"' => [1, 2, 3, 4, 5],
                'TEXT "total"' => [1, 2, 3, 4, 5, 6, 7],
                'TEXT "hotel"' => [3, 4],
                'TEXT "hotel" TEXT "chairs"' => [3, 4],
            ],
            'Sent' => ['TEXT "total"' => [1, 2], 'TEXT "hotel"' => [9]],
        ]);

        $hits = $this->search($storage)->search("What's the total for the hotel chairs?");

        self::assertSame(['TEXT "hotel" TEXT "chairs"'], array_values(array_unique(\array_slice($storage->searches, 6))));
        self::assertSame([4, 3], array_column($hits, 'uid_l'));
    }

    public function testWordsFoundInNoMailAreLeftOut(): void
    {
        $storage = new FtsSearchStorage(['INBOX' => ['TEXT "Agreements"' => [2, 5]]]);

        $hits = $this->search($storage)->search('Agreements with Kestrel?');

        self::assertSame(['TEXT "Agreements"'], array_values(array_unique(\array_slice($storage->searches, 4))));
        self::assertSame([5, 2], array_column($hits, 'uid_l'));
    }

    public function testWordsKeepTheirOrderWhenCountingFails(): void
    {
        $storage = new FtsSearchStorage([
            'INBOX' => ['TEXT "Lindqvist"' => null, 'TEXT "Lindqvist" TEXT "Bakery"' => [4]],
            'Sent' => ['TEXT "Lindqvist"' => null],
        ]);

        $hits = $this->search($storage)->search('How much are we charging Lindqvist Bakery?');

        self::assertSame('TEXT "Lindqvist" TEXT "Bakery"', $storage->searches[2]);
        self::assertSame([4], array_column($hits, 'uid_l'));
    }

    public function testNamesComeFirstEvenWhenOtherWordsAreRarer(): void
    {
        $storage = new FtsSearchStorage(['INBOX' => [
            'TEXT "Keller"' => [1, 2, 3, 4],
            'TEXT "agree"' => [3],
            'TEXT "proposal"' => [1, 2, 3, 4, 5],
        ]]);

        $this->search($storage)->search('Did Keller agree to our proposal?');

        self::assertSame('TEXT "Keller" TEXT "agree"', $storage->searches[6]);
    }

    public function testWordsInMoreThanAQuarterOfAllMailsAreLeftOut(): void
    {
        $storage = new FtsSearchStorage(
            ['INBOX' => ['TEXT "off"' => range(1, 100), 'TEXT "holiday"' => [7, 8]], 'Sent' => ['TEXT "off"' => [1]]],
            [],
            ['INBOX', 'Sent', 'Trash'],
            ['INBOX' => 250, 'Sent' => 50]
        );

        $hits = $this->search($storage)->search('When am I off for the holiday?');

        // 101 of 300 mails contain "off": only "holiday" is searched.
        self::assertSame(['TEXT "holiday"'], array_values(array_unique(\array_slice($storage->searches, 4))));
        self::assertSame([8, 7], array_column($hits, 'uid_l'));
    }

    public function testNoWordIsTooCommonInASmallMailbox(): void
    {
        $storage = new FtsSearchStorage(
            ['INBOX' => ['TEXT "off"' => [1, 2, 3], 'TEXT "holiday"' => [2, 3, 4, 5], 'TEXT "off" TEXT "holiday"' => [2, 3]]],
            [],
            ['INBOX'],
            ['INBOX' => 5]
        );

        $hits = $this->search($storage)->search('When am I off for the holiday?');

        self::assertSame('TEXT "off" TEXT "holiday"', $storage->searches[2]);
        self::assertSame([3, 2], array_column($hits, 'uid_l'));
    }

    public function testNoKeywordSearchWhenEveryWordIsTooCommonOrMissing(): void
    {
        $storage = new FtsSearchStorage(
            ['INBOX' => ['TEXT "off"' => range(1, 150)]],
            [],
            ['INBOX'],
            ['INBOX' => 200]
        );

        $hits = $this->search($storage)->search('When am I off over Christmas?');

        // Only the three word counts: the vector search answers alone.
        self::assertCount(3, $storage->searches);
        self::assertSame([], $hits);
    }

    public function testFoldersThatCannotBeCountedKeepWordsWithoutMatches(): void
    {
        // Sent cannot be counted, so "Bakery" may still be there: it is searched last instead of being left out.
        $storage = new FtsSearchStorage([
            'INBOX' => ['TEXT "charging"' => [1, 2, 3], 'TEXT "much"' => [1, 2, 3, 4], 'TEXT "Lindqvist"' => [7]],
            'Sent' => ['TEXT "Lindqvist"' => null],
        ]);

        $this->search($storage)->search('How much are we charging Lindqvist Bakery?');

        self::assertSame('TEXT "Lindqvist" TEXT "charging"', $storage->searches[5]);
    }

    public function testSearchFailsWhenMailFoldersAreUnavailable(): void
    {
        $this->expectException(\RuntimeException::class);

        // Roundcube returns no folders when the IMAP connection is down.
        $this->search(new FtsSearchStorage([], [], []))->search('How much are we charging Lindqvist Bakery?');
    }

    /**
     * @dataProvider provideBaseSubjectCases
     */
    public function testBaseSubject(string $subject, string $expected): void
    {
        self::assertSame($expected, RoundcubeFtsSearch::baseSubject($subject));
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideBaseSubjectCases(): iterable
    {
        yield 'reply' => ['Re: Brightwater Logistics: order', 'Brightwater Logistics: order'];

        yield 'nested reply and forward' => ['RE: Fwd: re: Offer', 'Offer'];

        yield 'numbered reply' => ['Re[2]: Offer', 'Offer'];

        yield 'Bosnian reply' => ['Odgovor: Ponuda', 'Ponuda'];

        yield 'quotes and backslashes removed' => ['Re: "Big" \ deal', 'Big deal'];

        yield 'plain subject' => ['Kitchen closed', 'Kitchen closed'];
    }

    public function testConversationMailsFollowTheirHitWithoutDuplicates(): void
    {
        $storage = new FtsSearchStorage(
            [
                'INBOX' => ['HEADER SUBJECT "Brightwater Logistics: order"' => [8, 9]],
                'Sent' => ['HEADER SUBJECT "Brightwater Logistics: order"' => [2]],
            ],
            ['INBOX/9' => 'Re: Brightwater Logistics: order', 'INBOX/8' => 'Brightwater Logistics: order', 'INBOX/3' => 'Hello']
        );

        $hits = $this->search($storage)->withConversations([self::hit('INBOX', 9), self::hit('INBOX', 8), self::hit('INBOX', 3)], 8);

        self::assertSame(['INBOX/9', 'INBOX/3', 'INBOX/8', 'Sent/2'], array_map(static function (array $hit): string {
            return $hit['mailbox_s'] . '/' . $hit['uid_l'];
        }, $hits));
        self::assertSame(['HEADER SUBJECT "Brightwater Logistics: order"'], array_values(array_unique($storage->searches)));
    }

    public function testOneLongConversationLeavesRoomForOtherConversations(): void
    {
        $storage = new FtsSearchStorage(
            ['INBOX' => ['HEADER SUBJECT "Nordlicht Hotel: chairs"' => [1, 2, 3, 4, 5, 6]]],
            [
                'INBOX/6' => 'Re: Nordlicht Hotel: chairs',
                'INBOX/5' => 'Re: Nordlicht Hotel: chairs',
                'INBOX/20' => 'Brightwater Logistics: price',
                'INBOX/30' => 'Lindqvist Bakery: order',
            ]
        );

        $hits = $this->search($storage)->withConversations(
            [self::hit('INBOX', 6), self::hit('INBOX', 5), self::hit('INBOX', 20), self::hit('INBOX', 30)],
            4
        );

        self::assertSame(['INBOX/6', 'INBOX/20', 'INBOX/5', 'INBOX/4'], array_map(static function (array $hit): string {
            return $hit['mailbox_s'] . '/' . $hit['uid_l'];
        }, $hits));
    }

    public function testConversationsStopAtTheLimit(): void
    {
        $storage = new FtsSearchStorage(
            ['INBOX' => ['HEADER SUBJECT "Long conversation"' => [1, 2, 3, 4]]],
            ['INBOX/4' => 'Re: Long conversation']
        );

        self::assertCount(3, $this->search($storage)->withConversations([self::hit('INBOX', 4)], 3));
    }

    public function testShortSubjectsAreNotUsedForConversationSearch(): void
    {
        $storage = new FtsSearchStorage([], ['INBOX/5' => 'Re: Hi']);

        self::assertCount(1, $this->search($storage)->withConversations([self::hit('INBOX', 5)], 8));
        self::assertSame([], $storage->searches);
    }

    private function search(FtsSearchStorage $storage): RoundcubeFtsSearch
    {
        $rcmail = new FtsSearchRcmail();
        $rcmail->storage = $storage;

        return new RoundcubeFtsSearch($rcmail);
    }

    /** @return array<string, mixed> */
    private static function hit(string $folder, int $uid): array
    {
        return ['mailbox_s' => $folder, 'uid_l' => $uid, 'uidvalidity_l' => 1, 'part_s' => '1', 'offset_i' => 0];
    }
}

final class FtsSearchRcmail extends \rcmail
{
    public function __construct()
    {
    }
}

final class FtsSearchStorage
{
    /** @var array<int, string> */
    public array $searches = [];

    /** @var array<string, array<string, null|array<int, int>>> UIDs per folder and search command; null fails */
    private array $results;

    /** @var array<string, string> Subject per "folder/uid" */
    private array $subjects;

    /** @var array<int, string> */
    private array $folders;

    /** @var array<string, int> Mails per folder */
    private array $sizes;

    /**
     * @param array<string, array<string, null|array<int, int>>> $results
     * @param array<string, string>                              $subjects
     * @param array<int, string>                                 $folders
     * @param array<string, int>                                 $sizes    mails per folder; 0 when not given
     */
    public function __construct(array $results, array $subjects = [], array $folders = ['INBOX', 'Sent', 'Trash'], array $sizes = [])
    {
        $this->results = $results;
        $this->subjects = $subjects;
        $this->folders = $folders;
        $this->sizes = $sizes;
    }

    public function count(string $folder, string $mode): int
    {
        return $this->sizes[$folder] ?? 0;
    }

    /** @return array<int, string> */
    public function list_folders_subscribed(): array
    {
        return $this->folders;
    }

    public function search_once(string $folder, string $command): FtsSearchResult
    {
        $this->searches[] = $command;

        return new FtsSearchResult(\array_key_exists($command, $this->results[$folder] ?? []) ? $this->results[$folder][$command] : []);
    }

    /** @return array<string, int> */
    public function folder_data(string $folder): array
    {
        return ['UIDVALIDITY' => 1];
    }

    public function get_message_headers(int $uid, string $folder): ?\rcube_message_header
    {
        $subject = $this->subjects[$folder . '/' . $uid] ?? null;
        if ($subject === null) {
            return null;
        }
        $headers = new FtsSearchHeader();
        $headers->subject = $subject;

        return $headers;
    }
}

final class FtsSearchResult
{
    /** @var null|array<int, int> null for a failed search */
    private ?array $uids;

    /** @param null|array<int, int> $uids */
    public function __construct(?array $uids)
    {
        $this->uids = $uids;
    }

    public function is_error(): bool
    {
        return $this->uids === null;
    }

    public function is_empty(): bool
    {
        return $this->uids === null || $this->uids === [];
    }

    public function count(): int
    {
        return \count($this->uids ?? []);
    }

    /** @return array<int, int> */
    public function get(): array
    {
        return $this->uids ?? [];
    }
}

/** Returns the subject as stored; Roundcube's MIME decoding needs a full Roundcube setup. */
final class FtsSearchHeader extends \rcube_message_header
{
    /**
     * @param string $name
     * @param bool   $decode
     */
    public function get($name, $decode = true)
    {
        return $this->{$name} ?? null;
    }
}
