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
            [
                'INBOX/9' => 'Re: Brightwater Logistics: order',
                'INBOX/8' => 'Brightwater Logistics: order',
                'INBOX/3' => 'Hello',
                'Sent/2' => 'Re: Brightwater Logistics: order',
            ]
        );

        $hits = $this->search($storage)->withConversations([self::hit('INBOX', 9), self::hit('INBOX', 8), self::hit('INBOX', 3)], 8);

        // Each conversation's best hit first; then the Brightwater conversation's other hit and thread mail.
        self::assertSame(['INBOX/9', 'INBOX/3', 'INBOX/8', 'Sent/2'], self::keys($hits));
        self::assertSame(['HEADER SUBJECT "Brightwater Logistics: order"'], array_values(array_unique($storage->searches)));
    }

    public function testOneLongConversationIsCappedSoOthersGetTheirBestHit(): void
    {
        $storage = new FtsSearchStorage(
            ['INBOX' => ['HEADER SUBJECT "Nordlicht Hotel: chairs"' => [1, 2, 3, 4, 5, 6]]],
            self::subjects('INBOX', range(1, 6), 'Re: Nordlicht Hotel: chairs') + [
                'INBOX/20' => 'Brightwater Logistics: price',
                'INBOX/30' => 'Lindqvist Bakery: order',
            ]
        );

        $hits = $this->search($storage)->withConversations(
            [self::hit('INBOX', 6), self::hit('INBOX', 5), self::hit('INBOX', 20), self::hit('INBOX', 30)],
            4
        );

        // Best hits of two conversations fill half of the slots; then the stronger Nordlicht conversation.
        self::assertSame(['INBOX/6', 'INBOX/20', 'INBOX/5', 'INBOX/4'], self::keys($hits));
    }

    public function testNewestMailOfAConversationIsAddedToAnOldHit(): void
    {
        $storage = new FtsSearchStorage(
            ['INBOX' => ['HEADER SUBJECT "Nordlicht Hotel: chairs"' => [1, 2, 3, 4, 5, 6]]],
            self::subjects('INBOX', range(1, 6), 'Re: Nordlicht Hotel: chairs')
        );

        $hits = $this->search($storage)->withConversations([self::hit('INBOX', 2)], 2);

        self::assertSame(['INBOX/2', 'INBOX/6'], self::keys($hits));
    }

    public function testNewestMailIsFoundAcrossFoldersByDate(): void
    {
        $storage = new FtsSearchStorage(
            [
                'INBOX' => ['HEADER SUBJECT "Nordlicht Hotel: chairs"' => [1, 9]],
                'Sent' => ['HEADER SUBJECT "Nordlicht Hotel: chairs"' => [3]],
            ],
            [
                'INBOX/1' => ['subject' => 'Nordlicht Hotel: chairs', 'date' => '2026-11-10'],
                'INBOX/9' => ['subject' => 'Re: Nordlicht Hotel: chairs', 'date' => '2026-11-18'],
                'Sent/3' => ['subject' => 'Re: Nordlicht Hotel: chairs', 'date' => '2026-12-03'],
            ]
        );

        $hits = $this->search($storage)->withConversations([self::hit('INBOX', 1)], 2);

        self::assertSame(['INBOX/1', 'Sent/3'], self::keys($hits));
    }

    public function testConversationWithSeveralHitsComesBeforeOneLuckyHit(): void
    {
        $storage = new FtsSearchStorage([], self::subjects('INBOX', [2, 3, 4], 'Re: Nordlicht Hotel: chairs') + [
            'INBOX/10' => 'Lindqvist Bakery: counters',
        ]);

        $hits = $this->search($storage)->withConversations(
            [self::hit('INBOX', 10), self::hit('INBOX', 2), self::hit('INBOX', 3), self::hit('INBOX', 4)],
            2
        );

        self::assertSame(['INBOX/2', 'INBOX/3'], self::keys($hits));
    }

    public function testConversationAddsAtMostThreadCapMailsThatMatchedNothing(): void
    {
        $storage = new FtsSearchStorage(
            ['INBOX' => ['HEADER SUBJECT "Big project: plan"' => range(11, 20)]],
            self::subjects('INBOX', range(11, 20), 'Re: Big project: plan') + [
                'INBOX/31' => 'Customer A order', 'INBOX/32' => 'Customer B order', 'INBOX/33' => 'Customer C order',
                'INBOX/34' => 'Customer D order', 'INBOX/35' => 'Customer E order', 'INBOX/36' => 'Customer F order',
            ]
        );

        $hits = $this->search($storage)->withConversations(array_map(
            static fn (int $uid): array => self::hit('INBOX', $uid),
            [20, 31, 32, 33, 34, 35, 36]
        ), 8);

        // Half of the slots: best hits; then threadCap(8) = 3 newest project mails; then the next best hit.
        self::assertSame(3, RoundcubeFtsSearch::threadCap(8));
        self::assertSame(['INBOX/20', 'INBOX/31', 'INBOX/32', 'INBOX/33', 'INBOX/19', 'INBOX/18', 'INBOX/17', 'INBOX/34'], self::keys($hits));
    }

    public function testRepeatedMailingsWithTheSameSubjectAreNotAConversation(): void
    {
        $newsletter = ['subject' => 'Webinar: closing deals', 'from' => 'news@vendor.example', 'to' => 'alice@test.local'];
        $storage = new FtsSearchStorage(
            ['INBOX' => ['HEADER SUBJECT "Webinar: closing deals"' => [1, 2, 3, 4]]],
            ['INBOX/1' => $newsletter, 'INBOX/2' => $newsletter, 'INBOX/3' => $newsletter, 'INBOX/4' => $newsletter]
        );

        // Several hits: each counts on its own, and no subject search is made.
        $hits = $this->search($storage)->withConversations([self::hit('INBOX', 1), self::hit('INBOX', 2)], 8);
        self::assertSame(['INBOX/1', 'INBOX/2'], self::keys($hits));
        self::assertSame([], $storage->searches);

        // One hit: the subject search finds only more mailings, so none of them is added.
        $hits = $this->search($storage)->withConversations([self::hit('INBOX', 3)], 8);
        self::assertSame(['INBOX/3'], self::keys($hits));
    }

    public function testMailsWithTheSameSubjectFromOtherPeopleAreLeftOut(): void
    {
        $storage = new FtsSearchStorage(
            ['INBOX' => ['HEADER SUBJECT "Invoice 2026"' => [5, 6, 7, 8]]],
            [
                'INBOX/5' => ['subject' => 'Invoice 2026', 'from' => 'Petra <petra@nordlicht.example>', 'to' => 'Alice <alice@test.local>'],
                'INBOX/6' => ['subject' => 'Re: Invoice 2026', 'from' => 'alice@test.local', 'to' => 'petra@nordlicht.example'],
                'INBOX/7' => ['subject' => 'Invoice 2026', 'from' => 'bob@other.example', 'to' => 'alice@test.local'],
                'INBOX/8' => ['subject' => 'Invoice 2026 reminder', 'from' => 'petra@nordlicht.example', 'to' => 'alice@test.local'],
            ]
        );

        $hits = $this->search($storage, ['ALICE@test.local'])->withConversations([self::hit('INBOX', 5)], 8);

        // 7 shares only the user's own address; 8 only contains the subject.
        self::assertSame(['INBOX/5', 'INBOX/6'], self::keys($hits));
    }

    public function testConversationsStopAtTheLimit(): void
    {
        $storage = new FtsSearchStorage(
            ['INBOX' => ['HEADER SUBJECT "Long conversation"' => [1, 2, 3, 4]]],
            self::subjects('INBOX', [1, 2, 3, 4], 'Re: Long conversation')
        );

        self::assertCount(3, $this->search($storage)->withConversations([self::hit('INBOX', 4)], 3));
    }

    public function testShortSubjectsAreNotUsedForConversationSearch(): void
    {
        $storage = new FtsSearchStorage([], ['INBOX/5' => 'Re: Hi']);

        self::assertCount(1, $this->search($storage)->withConversations([self::hit('INBOX', 5)], 8));
        self::assertSame([], $storage->searches);
    }

    /** @param array<int, string> $ownAddresses */
    private function search(FtsSearchStorage $storage, array $ownAddresses = []): RoundcubeFtsSearch
    {
        $rcmail = new FtsSearchRcmail();
        $rcmail->storage = $storage;
        if ($ownAddresses !== []) {
            $rcmail->user = new FtsSearchUser($ownAddresses);
        }

        return new RoundcubeFtsSearch($rcmail);
    }

    /**
     * @param array<int, array<string, mixed>> $hits
     *
     * @return array<int, string>
     */
    private static function keys(array $hits): array
    {
        return array_map(static fn (array $hit): string => $hit['mailbox_s'] . '/' . $hit['uid_l'], $hits);
    }

    /**
     * @param array<int, int> $uids
     *
     * @return array<string, string>
     */
    private static function subjects(string $folder, array $uids, string $subject): array
    {
        $subjects = [];
        foreach ($uids as $uid) {
            $subjects[$folder . '/' . $uid] = $subject;
        }

        return $subjects;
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

final class FtsSearchUser extends \rcube_user
{
    /** @var array<int, string> */
    private array $addresses;

    /** @param array<int, string> $addresses */
    public function __construct(array $addresses)
    {
        $this->addresses = $addresses;
    }

    /**
     * @param bool $default
     *
     * @return array<int, array<string, string>>
     */
    public function list_emails($default = false)
    {
        return array_map(static fn (string $email): array => ['email' => $email], $this->addresses);
    }
}

final class FtsSearchStorage
{
    /** @var array<int, string> */
    public array $searches = [];

    /** @var array<string, array<string, null|array<int, int>>> UIDs per folder and search command; null fails */
    private array $results;

    /** @var array<string, array{subject: string, date?: string, from?: string, to?: string}|string> Headers per "folder/uid" */
    private array $subjects;

    /** @var array<int, string> */
    private array $folders;

    /** @var array<string, int> Mails per folder */
    private array $sizes;

    /**
     * @param array<string, array<string, null|array<int, int>>>                                      $results
     * @param array<string, array{subject: string, date?: string, from?: string, to?: string}|string> $subjects subject, or headers; the date defaults to the UID
     * @param array<int, string>                                                                      $folders
     * @param array<string, int>                                                                      $sizes    mails per folder; 0 when not given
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
        $data = $this->subjects[$folder . '/' . $uid] ?? null;
        if ($data === null) {
            return null;
        }
        $data = \is_string($data) ? ['subject' => $data] : $data;
        $headers = new FtsSearchHeader();
        $headers->uid = $uid;
        $headers->subject = $data['subject'];
        $headers->timestamp = isset($data['date']) ? (int) strtotime($data['date']) : $uid;
        $headers->from = $data['from'] ?? '';
        $headers->to = $data['to'] ?? '';
        $headers->cc = '';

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
