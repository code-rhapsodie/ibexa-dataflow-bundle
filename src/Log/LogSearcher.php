<?php

declare(strict_types=1);

namespace CodeRhapsodie\IbexaDataflowBundle\Log;

/**
 * Searches a log (any iterable of lines) without loading it in memory.
 *
 * Matching lines are returned in blocks with surrounding context; overlapping windows are merged.
 */
final readonly class LogSearcher
{
    public const int MAX_PATTERN_LENGTH = 200;
    public const int BACKTRACK_LIMIT = 100000;

    /**
     * @param iterable<string> $lines
     *
     * @throws \InvalidArgumentException when the regex is invalid or too expensive
     *
     * @return array{
     *     matches: list<array{start_line: int, end_line: int, match_count: int, text: string}>,
     *     returned_matches: int,
     *     total_matches: int,
     *     total_is_exact: bool,
     *     has_more: bool,
     *     truncated: bool,
     *     scanned_lines: int
     * }
     */
    public function search(
        iterable $lines,
        string $search,
        bool $regex = false,
        int $contextLines = 3,
        int $offset = 0,
        int $limit = 10,
        int $maxScanBytes = 20_971_520,
        int $maxResponseBytes = 65_536,
    ): array {
        $contextLines = max(0, $contextLines);
        $offset = max(0, $offset);
        $limit = max(1, $limit);
        $matcher = $this->createMatcher($search, $regex);

        $previousBacktrackLimit = ini_set('pcre.backtrack_limit', (string) self::BACKTRACK_LIMIT);

        try {
            return $this->scan($lines, $matcher, $contextLines, $offset, $limit, $maxScanBytes, $maxResponseBytes);
        } finally {
            if ($previousBacktrackLimit !== false) {
                ini_set('pcre.backtrack_limit', $previousBacktrackLimit);
            }
        }
    }

    /**
     * Returns the head of the log, capped in size.
     *
     * @param iterable<string> $lines
     *
     * @return array{text: string, line_count: int, truncated: bool}
     */
    public function head(iterable $lines, int $maxBytes = 65_536): array
    {
        $text = '';
        $count = 0;
        $truncated = false;

        foreach ($lines as $line) {
            $line = rtrim($line, "\r\n");
            if (strlen($text) + strlen($line) + 1 > $maxBytes) {
                $truncated = true;
                break;
            }
            $text .= $line."\n";
            ++$count;
        }

        return ['text' => $text, 'line_count' => $count, 'truncated' => $truncated];
    }

    /**
     * @return \Closure(string): bool
     */
    private function createMatcher(string $search, bool $regex): \Closure
    {
        if ($search === '') {
            throw new \InvalidArgumentException('The search term must not be empty.');
        }

        if (!$regex) {
            return static fn (string $line): bool => stripos($line, $search) !== false;
        }

        if (strlen($search) > self::MAX_PATTERN_LENGTH) {
            throw new \InvalidArgumentException(sprintf('The regular expression is too long (%d characters max).', self::MAX_PATTERN_LENGTH));
        }

        $pattern = '~'.str_replace('~', '\~', $search).'~iu';
        if (@preg_match($pattern, '') === false) {
            throw new \InvalidArgumentException('Invalid regular expression: '.preg_last_error_msg());
        }

        return static function (string $line) use ($pattern): bool {
            $result = @preg_match($pattern, $line);
            if ($result === false) {
                throw new \InvalidArgumentException('The regular expression is too expensive to run on this log: '.preg_last_error_msg());
            }

            return $result === 1;
        };
    }

    /**
     * @param iterable<string>         $lines
     * @param \Closure(string): bool   $matcher
     */
    private function scan(iterable $lines, \Closure $matcher, int $context, int $offset, int $limit, int $maxScanBytes, int $maxResponseBytes): array
    {
        $blocks = [];
        /** @var array{start: int, lines: list<string>, matches: int}|null $current */
        $current = null;
        /** @var array<int, string> $before keyed by line number */
        $before = [];
        $afterRemaining = 0;
        $lineNo = 0;
        $scannedBytes = 0;
        $responseBytes = 0;
        $matchIndex = 0;
        $returned = 0;
        $hasMore = false;
        $truncated = false;
        $completed = true;

        $close = static function () use (&$blocks, &$current, &$before): void {
            if ($current === null) {
                return;
            }
            $blocks[] = [
                'start_line' => $current['start'],
                'end_line' => $current['start'] + count($current['lines']) - 1,
                'match_count' => $current['matches'],
                'text' => implode("\n", $current['lines']),
            ];
            $current = null;
            $before = [];
        };

        foreach ($lines as $line) {
            ++$lineNo;
            $line = rtrim($line, "\r\n");
            $scannedBytes += strlen($line) + 1;
            if ($scannedBytes > $maxScanBytes) {
                $truncated = true;
                $completed = false;
                break;
            }

            if ($matcher($line)) {
                ++$matchIndex;
                if ($matchIndex > $offset) {
                    if ($returned >= $limit) {
                        $hasMore = true;
                        $completed = false;
                        break;
                    }
                    ++$returned;
                    if ($current === null) {
                        $current = ['start' => $before === [] ? $lineNo : array_key_first($before), 'lines' => array_values($before), 'matches' => 0];
                        $before = [];
                    }
                    $current['lines'][] = $line;
                    ++$current['matches'];
                    $afterRemaining = $context;
                    $responseBytes += strlen($line) + 1;
                    if ($afterRemaining === 0) {
                        $close();
                    }
                    if ($responseBytes > $maxResponseBytes) {
                        $truncated = true;
                        $completed = false;
                        break;
                    }
                    continue;
                }
            }

            if ($current !== null) {
                $current['lines'][] = $line;
                $responseBytes += strlen($line) + 1;
                if (--$afterRemaining <= 0) {
                    $close();
                }
            } elseif ($context > 0) {
                $before[$lineNo] = $line;
                if (count($before) > $context) {
                    unset($before[array_key_first($before)]);
                }
            }
        }

        $close();

        return [
            'matches' => $blocks,
            'returned_matches' => $returned,
            'total_matches' => $matchIndex,
            'total_is_exact' => $completed,
            'has_more' => $hasMore,
            'truncated' => $truncated,
            'scanned_lines' => $lineNo,
        ];
    }
}
