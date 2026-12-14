<?php

declare(strict_types=1);

namespace HercegDoo\AIComposePlugin\AIEmailService\AskMail;

final class RoundcubeFtsSearch
{
    /** How many question words are counted to find the rarest ones. */
    private const COUNTED_TERMS = 4;

    /**
     * A word found in more than this share of all mails is too common to search with: it
     * would mostly find unrelated mail. The vector search still uses the whole question.
     */
    private const COMMON_SHARE = 0.25;

    /** Below this many mails, every word is "common" by chance, so the share rule is skipped. */
    private const COMMON_MIN_MAILS = 100;

    private \rcmail $rcmail;

    public function __construct(\rcmail $rcmail)
    {
        $this->rcmail = $rcmail;
    }

    /**
     * @throws \RuntimeException when the IMAP server could not be searched
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(string $question): array
    {
        $terms = $this->rarestFirst(self::termDetails($question));
        $results = $this->searchFolders(self::termCriteria($terms, 2), 10, 'fts');
        if ($results === [] && \count($terms) > 1) {
            // Two words must both appear; retry with the rarest one alone.
            $results = $this->searchFolders(self::termCriteria($terms, 1), 10, 'fts');
        }

        return \array_slice($results, 0, 40);
    }

    /**
     * Chooses the mails for the answer model by conversation (same subject without Re:/Fwd:).
     * Conversations are ranked by the sum of their best three hit scores, so a conversation with
     * several matching mails beats one lucky mail, but a huge thread cannot win by size alone.
     * Matching mails (hits) are evidence and come before thread mails that matched nothing:
     * 1. each conversation in turn adds its best hit and its newest mail, until half of the slots
     *    are used, so the model never takes an old mail for the latest state of a thread;
     * 2. those conversations add their other hits, at most half of the slots each;
     * 3. every further conversation adds its best hit;
     * 4. the conversations from step 1 add up to threadCap() of their newest other mails;
     * 5. slots left go to the remaining hits, then the remaining thread mails.
     * A mail found by subject joins a conversation only with exactly the same subject and, when the
     * hits name other people, at least one shared address besides the user's own, so generic
     * subjects such as "Invoice" do not merge unrelated mails. The result has at most $limit mails.
     *
     * @param array<int, array<string, mixed>> $hits fused hits, best first
     *
     * @return array<int, array<string, mixed>>
     */
    public function withConversations(array $hits, int $limit): array
    {
        $started = microtime(true);
        $headers = $this->mailHeaders(array_values(array_filter(array_map([self::class, 'hitKey'], $hits))));
        $conversations = [];
        foreach (array_values($hits) as $position => $hit) {
            $key = self::hitKey($hit);
            if ($key === null) {
                continue;
            }
            $subject = $headers[$key]['subject'] ?? '';
            // Mails with a short or unreadable subject each count as their own conversation.
            $id = mb_strlen($subject, 'UTF-8') < 8 ? "\0" . $key : mb_strtolower($subject, 'UTF-8');
            $conversations[$id] ??= ['subject' => $subject, 'hits' => [], 'score' => 0.0];
            if (isset($conversations[$id]['hits'][$key])) {
                continue;
            }
            if (\count($conversations[$id]['hits']) < 3) {
                $rank = $hit['rank'] ?? null;
                $conversations[$id]['score'] += \is_int($rank) || \is_float($rank) ? (float) $rank : 1 / (61 + $position);
            }
            $conversations[$id]['hits'][$key] = $hit;
        }
        $ownAddresses = $this->ownAddresses();
        foreach ($conversations as $id => $conversation) {
            // Repeated mailings such as newsletters share a subject but are not a conversation: none
            // of them is a reply or the user's own mail. Each one then counts on its own.
            if (\count($conversation['hits']) > 1 && !self::isThread(array_keys($conversation['hits']), $headers, $ownAddresses)) {
                unset($conversations[$id]);
                foreach ($conversation['hits'] as $key => $hit) {
                    $conversations["\0" . $key] = ['subject' => $conversation['subject'], 'hits' => [$key => $hit], 'score' => $conversation['score'] / \count($conversation['hits'])];
                }
            }
        }
        uasort($conversations, static fn (array $left, array $right): int => $right['score'] <=> $left['score']);

        $half = max(1, intdiv($limit, 2));
        $cap = self::threadCap($limit);
        $selected = [];
        $threads = [];
        // 1. Each conversation in turn: its best hit and its newest mail, until half of the slots are used.
        foreach ($conversations as $id => $conversation) {
            if (\count($selected) >= $half) {
                break;
            }
            $threads[$id] = microtime(true) - $started > 10 ? [] : $this->thread($id, $conversation, $headers, $ownAddresses);
            $first = array_merge(\array_slice(array_values($conversation['hits']), 0, 1), \array_slice($threads[$id], 0, 1));
            self::take($first, $selected, 2, $limit, $conversation['hits']);
        }
        // 2. Best conversation first, one at a time: its other hits (at most half of the slots),
        //    then up to threadCap() of its newest mails that matched nothing.
        foreach ($threads as $id => $thread) {
            $hits = array_values($conversations[$id]['hits']);
            self::take($hits, $selected, $half, $limit, $conversations[$id]['hits']);
            self::take($thread, $selected, $cap, $limit, $conversations[$id]['hits']);
        }
        // 3. The best hit of every further conversation, then any remaining hits.
        foreach ($conversations as $id => $conversation) {
            $hits = array_values($conversation['hits']);
            self::take($hits, $selected, 1, $limit, $conversation['hits']);
        }
        foreach ($conversations as $id => $conversation) {
            $hits = array_values($conversation['hits']);
            self::take($hits, $selected, $limit, $limit, $conversation['hits']);
        }

        return array_values($selected);
    }

    /** How many mails that matched nothing a conversation may add (its newest first). */
    public static function threadCap(int $limit): int
    {
        return max(3, min(5, intdiv($limit, 4)));
    }

    /**
     * Removes reply and forward prefixes and characters that cannot appear inside an
     * IMAP quoted string, so the result can be used in a HEADER SUBJECT search.
     */
    public static function baseSubject(string $subject): string
    {
        $subject = (string) preg_replace('/["\\\\\x00-\x1F\x7F]+/u', ' ', $subject);
        $subject = (string) preg_replace('/^(?:\s*(?:re|fwd?|aw|wg|sv|odg|odgovor)\s*(?:\[\d+\])?\s*:\s*)+/iu', '', $subject);

        return trim((string) preg_replace('/\s+/u', ' ', $subject));
    }

    public static function criteria(string $question, int $limit = 2): string
    {
        return self::termCriteria(self::terms($question), $limit);
    }

    /**
     * Search words from the question, most specific first: names (capitalized words
     * after the first word) before other words, then longer words before shorter ones.
     *
     * @return array<int, string>
     */
    public static function terms(string $question): array
    {
        return array_column(self::termDetails($question), 'term');
    }

    /**
     * The words of terms() with whether each one is a name.
     *
     * @return array<int, array{term: string, name: bool, length: int}>
     */
    private static function termDetails(string $question): array
    {
        preg_match_all('/[\pL\pN]{3,}/u', $question, $matches);
        $stopwords = ['what', 'when', 'where', 'which', 'does', 'did', 'have', 'with', 'about',
            'the', 'and', 'for', 'are', 'was', 'were', 'has', 'had', 'you', 'your', 'our', 'that', 'this',
            'from', 'who', 'how', 'why', 'they', 'them', 'their', 'there', 'will', 'can', 'any',
            'koji', 'koja', 'koje', 'kada', 'gdje', 'koliko', 'imam', 'samo', 'bilo', 'poruka', 'mail',
            'šta', 'sta', 'što', 'kako', 'zašto', 'zasto', 'ima', 'smo', 'ste', 'nam', 'nas'];
        $terms = [];
        foreach ($matches[0] as $index => $term) {
            $lower = mb_strtolower($term, 'UTF-8');
            if (!\in_array($lower, $stopwords, true) && !isset($terms[$lower])) {
                $isName = $index > 0 && preg_match('/^\p{Lu}\p{Ll}/u', $term) === 1;
                $terms[$lower] = ['term' => $term, 'name' => $isName, 'length' => mb_strlen($term, 'UTF-8')];
            }
        }
        uasort($terms, static function (array $left, array $right): int {
            return [$right['name'], $right['length']] <=> [$left['name'], $left['length']];
        });

        return array_values($terms);
    }

    /**
     * Orders the first few search words for the IMAP search. Names come first, as in terms();
     * within names and within other words, the word fewer mails contain comes first, so
     * "hotel" is searched before "chairs" and "total". Only the number of matches is
     * requested, not the list of mails. Left out:
     * - words no mail contains, when every folder could be counted;
     * - words found in more than COMMON_SHARE of all mails (in mailboxes of COMMON_MIN_MAILS or more).
     * If counting fails, the words keep the order of terms().
     *
     * @param array<int, array{term: string, name: bool, length: int}> $details
     *
     * @return array<int, string>
     */
    private function rarestFirst(array $details): array
    {
        $terms = array_column($details, 'term');
        $candidates = \array_slice($details, 0, self::COUNTED_TERMS);
        if (\count($candidates) < 2) {
            return $terms;
        }
        $started = microtime(true);
        $counts = array_fill(0, \count($candidates), 0);
        $counted = 0;
        $complete = true;
        $mails = 0;
        $mailsKnown = true;
        try {
            $folders = $this->rcmail->storage->list_folders_subscribed();
        } catch (\Throwable $error) {
            $folders = [];
        }
        foreach ($folders as $folder) {
            if (!\is_string($folder) || self::excluded($folder)) {
                continue;
            }
            if (microtime(true) - $started > 2) {
                // Folders are counted whole, so the folders counted so far still compare fairly.
                $complete = false;

                break;
            }
            $folderCounts = [];
            foreach ($candidates as $index => $candidate) {
                $count = $this->countMatches($folder, self::termCriteria([$candidate['term']], 1));
                if ($count === null) {
                    $folderCounts = null;

                    break;
                }
                $folderCounts[$index] = $count;
            }
            if ($folderCounts === null) {
                $complete = false;

                continue;
            }
            ++$counted;
            foreach ($folderCounts as $index => $count) {
                $counts[$index] += $count;
            }
            $folderMails = $this->folderSize($folder);
            if ($folderMails === null) {
                $mailsKnown = false;
            } else {
                $mails += $folderMails;
            }
        }
        if ($counted === 0) {
            return $terms;
        }
        $order = array_keys($candidates);
        if ($complete) {
            // A word no mail contains would make the two-word search find nothing.
            $order = array_filter($order, static fn (int $index): bool => $counts[$index] > 0);
        }
        if ($mailsKnown && $mails >= self::COMMON_MIN_MAILS) {
            $order = array_filter($order, static fn (int $index): bool => $counts[$index] <= $mails * self::COMMON_SHARE);
        }
        $order = array_values($order);
        usort($order, static function (int $left, int $right) use ($counts, $candidates): int {
            // Words not found in the folders counted so far go last: they may exist in the others.
            return [$counts[$left] === 0, !$candidates[$left]['name'], $counts[$left], $left]
                <=> [$counts[$right] === 0, !$candidates[$right]['name'], $counts[$right], $right];
        });

        // Only the first two words are ever searched, so uncounted later words are not needed.
        return array_map(static fn (int $index): string => $candidates[$index]['term'], $order);
    }

    /** How many mails the folder holds; null when unknown. */
    private function folderSize(string $folder): ?int
    {
        try {
            $size = $this->rcmail->storage->count($folder, 'ALL');

            return \is_int($size) && $size >= 0 ? $size : null;
        } catch (\Throwable $error) {
            return null;
        }
    }

    /**
     * How many mails in the folder match the criteria; null when the folder could not be searched.
     * With IMAP ESEARCH the server returns only the count, so a common word in a large mailbox
     * does not transfer a long list of message numbers.
     */
    private function countMatches(string $folder, string $criteria): ?int
    {
        $command = preg_match('/[^\x00-\x7F]/', $criteria) ? 'CHARSET UTF-8 ' . $criteria : $criteria;
        try {
            $storage = $this->rcmail->storage;
            $found = $storage instanceof \rcube_imap && $storage->conn instanceof \rcube_imap_generic
                && $storage->check_connection() && $storage->get_capability('ESEARCH')
                ? $storage->conn->search($folder, $command, true, ['COUNT'])
                : $storage->search_once($folder, $command);

            return $found->is_error() ? null : $found->count();
        } catch (\Throwable $error) {
            return null;
        }
    }

    /** @param array<int, string> $terms */
    private static function termCriteria(array $terms, int $limit): string
    {
        return implode(' ', array_map(static function (string $term): string {
            return 'TEXT "' . $term . '"';
        }, \array_slice($terms, 0, $limit)));
    }

    /**
     * Runs one IMAP search in every subscribed folder that may hold evidence.
     *
     * @throws \RuntimeException when no folder list is available or every folder search failed,
     *                           so a broken IMAP connection is not mistaken for "no results"
     *
     * @return array<int, array<string, mixed>>
     */
    private function searchFolders(string $criteria, int $perFolder, string $prefix): array
    {
        if ($criteria === '') {
            return [];
        }
        $command = preg_match('/[^\x00-\x7F]/', $criteria) ? 'CHARSET UTF-8 ' . $criteria : $criteria;
        $results = [];
        $started = microtime(true);
        $searched = 0;
        $failed = 0;
        try {
            $folders = $this->rcmail->storage->list_folders_subscribed();
        } catch (\Throwable $error) {
            $folders = [];
        }
        // Roundcube returns an empty list when the IMAP connection is down; every mailbox has an INBOX.
        if ($folders === []) {
            throw new \RuntimeException('Mail folders unavailable');
        }
        foreach ($folders as $folder) {
            if (microtime(true) - $started > 8 || \count($results) >= 60) {
                break;
            }
            if (!\is_string($folder) || self::excluded($folder)) {
                continue;
            }
            ++$searched;
            try {
                $found = $this->rcmail->storage->search_once($folder, $command);
                if ($found->is_error()) {
                    ++$failed;

                    continue;
                }
                if ($found->is_empty() || $found->count() > 10000) {
                    continue;
                }
                $data = $this->rcmail->storage->folder_data($folder);
                $validity = $data['UIDVALIDITY'] ?? null;
                if (!is_numeric($validity) || (int) $validity < 1) {
                    continue;
                }
                $uids = $found->get();
                foreach (array_reverse(\array_slice($uids, -$perFolder)) as $uid) {
                    if (!is_numeric($uid) || (int) $uid < 1) {
                        continue;
                    }
                    $results[] = [
                        'id' => $prefix . ':' . hash('sha256', $folder . "\0" . $uid),
                        'mailbox_s' => $folder,
                        'uid_l' => (int) $uid,
                        'uidvalidity_l' => (int) $validity,
                        'part_s' => '1',
                        'offset_i' => 0,
                        'fts' => true,
                    ];
                }
            } catch (\Throwable $error) {
                // Other folders and vector search remain available.
                ++$failed;
            }
        }
        if ($searched > 0 && $failed === $searched) {
            throw new \RuntimeException('Mail search failed');
        }

        return $results;
    }

    /** @param array<string, mixed> $hit */
    private static function hitKey(array $hit): ?string
    {
        $folder = $hit['mailbox_s'] ?? null;
        $uid = $hit['uid_l'] ?? null;

        return \is_string($folder) && \is_int($uid) ? $folder . "\0" . $uid : null;
    }

    /**
     * The other mails of a conversation found by subject, newest first.
     *
     * @param array{subject: string, hits: array<string, array<string, mixed>>, score: float}                                        $conversation
     * @param array<string, array{subject: string, time: int, addresses: array<int, string>, from: array<int, string>, reply: bool}> $headers
     * @param array<int, string>                                                                                                     $ownAddresses
     *
     * @return array<int, array<string, mixed>>
     */
    private function thread(string $id, array $conversation, array &$headers, array $ownAddresses): array
    {
        if (str_starts_with($id, "\0")) {
            return [];
        }
        try {
            $found = $this->searchFolders('HEADER SUBJECT "' . $conversation['subject'] . '"', 10, 'thread');
        } catch (\RuntimeException $error) {
            // The hits found so far still reach the answer model.
            return [];
        }
        $headers += $this->mailHeaders(array_values(array_filter(array_map([self::class, 'hitKey'], $found))));
        $people = [];
        foreach (array_keys($conversation['hits']) as $key) {
            $people = array_merge($people, $headers[$key]['addresses'] ?? []);
        }
        $people = array_diff($people, $ownAddresses);
        $thread = [];
        foreach ($found as $mail) {
            $key = self::hitKey($mail);
            $header = $key === null ? null : ($headers[$key] ?? null);
            // HEADER SUBJECT matches any subject that contains the text, so compare the whole subject.
            if ($header === null || mb_strtolower($header['subject'], 'UTF-8') !== $id) {
                continue;
            }
            if ($people !== [] && array_intersect($people, $header['addresses']) === []) {
                continue;
            }
            $thread[] = $mail + ['time' => $header['time']];
        }
        $keys = array_merge(array_keys($conversation['hits']), array_filter(array_map([self::class, 'hitKey'], $thread)));
        if (!self::isThread($keys, $headers, $ownAddresses)) {
            return [];
        }
        usort($thread, static fn (array $left, array $right): int => $right['time'] <=> $left['time']);

        return array_map(static function (array $mail): array {
            unset($mail['time']);

            return $mail;
        }, $thread);
    }

    /**
     * Whether the mails form a conversation: at least one is a reply or forward, or the user's own mail.
     *
     * @param array<int, string>                                                                                                     $keys
     * @param array<string, array{subject: string, time: int, addresses: array<int, string>, from: array<int, string>, reply: bool}> $headers
     * @param array<int, string>                                                                                                     $ownAddresses
     */
    private static function isThread(array $keys, array $headers, array $ownAddresses): bool
    {
        foreach ($keys as $key) {
            $header = $headers[$key] ?? null;
            if ($header !== null && ($header['reply'] || array_intersect($header['from'], $ownAddresses) !== [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Moves up to $count mails not selected yet from the front of $mails into $selected.
     * A mail that is also a hit keeps the hit's data, which may point to the best matching
     * part of a long mail.
     *
     * @param array<int, array<string, mixed>>    $mails
     * @param array<string, array<string, mixed>> $selected
     * @param array<string, array<string, mixed>> $hits     the conversation's hits by key
     *
     * @return int how many mails were added
     */
    private static function take(array $mails, array &$selected, int $count, int $limit, array $hits): int
    {
        $added = 0;
        foreach ($mails as $mail) {
            if ($added >= $count || \count($selected) >= $limit) {
                break;
            }
            $key = self::hitKey($mail);
            if ($key !== null && !isset($selected[$key])) {
                $selected[$key] = $hits[$key] ?? $mail;
                ++$added;
            }
        }

        return $added;
    }

    /**
     * Subject without reply prefixes, date and lower-case addresses of each mail, read with
     * one IMAP header request per folder. Mails whose headers cannot be read are left out.
     *
     * @param array<int, string> $keys folder and UID joined by "\0"
     *
     * @return array<string, array{subject: string, time: int, addresses: array<int, string>, from: array<int, string>, reply: bool}>
     */
    private function mailHeaders(array $keys): array
    {
        $uids = [];
        foreach ($keys as $key) {
            [$folder, $uid] = explode("\0", $key, 2);
            $uids[$folder][] = (int) $uid;
        }
        $result = [];
        foreach ($uids as $folder => $list) {
            try {
                $storage = $this->rcmail->storage;
                $headers = $storage instanceof \rcube_imap
                    ? $storage->fetch_headers((string) $folder, $list, false)
                    : array_map(static fn (int $uid) => $storage->get_message_headers($uid, (string) $folder), $list);
            } catch (\Throwable $error) {
                continue;
            }
            foreach ($headers as $header) {
                if (!$header instanceof \rcube_message_header || !is_numeric($header->uid)) {
                    continue;
                }
                $time = \is_int($header->timestamp) && $header->timestamp > 0
                    ? $header->timestamp
                    : (int) strtotime((string) $header->date);
                $subject = (string) $header->get('subject');
                $result[$folder . "\0" . (int) $header->uid] = [
                    'subject' => self::baseSubject($subject),
                    'time' => $time,
                    'addresses' => self::addresses(implode(' ', [$header->from, $header->to, $header->cc])),
                    'from' => self::addresses((string) $header->from),
                    'reply' => preg_match('/^\s*(?:re|fwd?|aw|wg|sv|odg|odgovor)\s*(?:\[\d+\])?\s*:/iu', $subject) === 1,
                ];
            }
        }

        return $result;
    }

    /** @return array<int, string> the e-mail addresses in a header value, lower case */
    private static function addresses(string $value): array
    {
        preg_match_all('/[^\s<>"\',;:()]+@[^\s<>"\',;:()]+/u', $value, $matches);

        return array_values(array_unique(array_map('strtolower', $matches[0])));
    }

    /** @return array<int, string> the signed-in user's addresses, lower case */
    private function ownAddresses(): array
    {
        try {
            $identities = $this->rcmail->user->list_emails();
        } catch (\Throwable $error) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($identity): string => \is_array($identity) && \is_string($identity['email'] ?? null) ? strtolower($identity['email']) : '',
            $identities
        )));
    }

    private static function excluded(string $folder): bool
    {
        $parts = preg_split('/[\/.]/u', mb_strtolower($folder, 'UTF-8'));
        foreach ($parts ?: [] as $part) {
            if (\in_array($part, ['spam', 'junk', 'trash', 'drafts', 'skice', 'smece', 'smeće'], true)) {
                return true;
            }
        }

        return false;
    }
}
