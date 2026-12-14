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
     * Adds the other mails of each hit's conversation (same subject without Re:/Fwd:)
     * after it, so a short reply such as "That date works for us" reaches the answer
     * model together with the mail it answers. First, up to half of the slots go to the
     * best hit of each separate conversation, so one long conversation cannot take every
     * slot from a question about several customers or deals.
     *
     * @param array<int, array<string, mixed>> $hits
     *
     * @return array<int, array<string, mixed>>
     */
    public function withConversations(array $hits, int $limit): array
    {
        $started = microtime(true);
        $result = [];
        $seen = [];
        $subjects = [];
        $covered = [];
        $coverage = max(1, intdiv($limit, 2));
        foreach ($hits as $hit) {
            if (\count($result) >= $coverage) {
                break;
            }
            $key = self::hitKey($hit);
            if ($key === null || isset($seen[$key])) {
                continue;
            }
            $subject = $this->hitSubject($hit, $key, $subjects);
            // Mails with a short or unreadable subject each count as their own conversation.
            $conversation = mb_strlen($subject, 'UTF-8') < 8 ? $key : mb_strtolower($subject, 'UTF-8');
            if (isset($covered[$conversation])) {
                continue;
            }
            $covered[$conversation] = true;
            $seen[$key] = true;
            $result[] = $hit;
        }
        $searched = [];
        foreach ($hits as $hit) {
            if (\count($result) >= $limit || microtime(true) - $started > 10) {
                break;
            }
            $key = self::hitKey($hit);
            if ($key === null) {
                continue;
            }
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $result[] = $hit;
            }
            $subject = $this->hitSubject($hit, $key, $subjects);
            if (mb_strlen($subject, 'UTF-8') < 8 || isset($searched[$subject])) {
                continue;
            }
            $searched[$subject] = true;
            try {
                $siblings = $this->searchFolders('HEADER SUBJECT "' . $subject . '"', 10, 'thread');
            } catch (\RuntimeException $error) {
                // The hits found so far still reach the answer model.
                $siblings = [];
            }
            foreach ($siblings as $sibling) {
                $siblingKey = $sibling['mailbox_s'] . "\0" . $sibling['uid_l'];
                if (\count($result) >= $limit) {
                    break;
                }
                if (!isset($seen[$siblingKey])) {
                    $seen[$siblingKey] = true;
                    $result[] = $sibling;
                }
            }
        }

        return $result;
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
     * The hit's subject without reply prefixes, read once per mail; '' when it cannot be read.
     *
     * @param array<string, mixed>  $hit
     * @param array<string, string> $subjects
     */
    private function hitSubject(array $hit, string $key, array &$subjects): string
    {
        if (!\array_key_exists($key, $subjects)) {
            $folder = $hit['mailbox_s'] ?? null;
            $uid = $hit['uid_l'] ?? null;
            try {
                $subjects[$key] = \is_string($folder) && \is_int($uid)
                    ? self::baseSubject((string) $this->rcmail->storage->get_message_headers($uid, $folder)->get('subject'))
                    : '';
            } catch (\Throwable $error) {
                $subjects[$key] = '';
            }
        }

        return $subjects[$key];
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
