<?php

declare(strict_types=1);

namespace CodeRhapsodie\IbexaDataflowBundle\Tests\Log;

use CodeRhapsodie\IbexaDataflowBundle\Log\LogSearcher;
use PHPUnit\Framework\TestCase;

class LogSearcherTest extends TestCase
{
    /**
     * @return list<string>
     */
    private static function lines(int $count, array $errors = []): array
    {
        $lines = [];
        for ($i = 1; $i <= $count; ++$i) {
            $lines[] = isset($errors[$i]) ? "ERROR $i {$errors[$i]}" : "info $i";
        }

        return $lines;
    }

    public function testSearchReturnsMatchWithContext(): void
    {
        $result = (new LogSearcher())->search(self::lines(20, [10 => 'boom']), 'error', contextLines: 2);

        $this->assertCount(1, $result['matches']);
        $this->assertSame(8, $result['matches'][0]['start_line']);
        $this->assertSame(12, $result['matches'][0]['end_line']);
        $this->assertSame("info 8\ninfo 9\nERROR 10 boom\ninfo 11\ninfo 12", $result['matches'][0]['text']);
        $this->assertSame(1, $result['total_matches']);
        $this->assertTrue($result['total_is_exact']);
        $this->assertFalse($result['has_more']);
    }

    public function testOverlappingWindowsAreMerged(): void
    {
        $result = (new LogSearcher())->search(self::lines(20, [5 => 'a', 7 => 'b']), 'error', contextLines: 2);

        $this->assertCount(1, $result['matches']);
        $this->assertSame(3, $result['matches'][0]['start_line']);
        $this->assertSame(9, $result['matches'][0]['end_line']);
        $this->assertSame(2, $result['matches'][0]['match_count']);
    }

    public function testContextIsCutAtLogBoundaries(): void
    {
        $result = (new LogSearcher())->search(self::lines(5, [1 => 'a', 5 => 'b']), 'error', contextLines: 3);

        $this->assertSame(1, $result['matches'][0]['start_line']);
        $this->assertSame(5, $result['matches'][count($result['matches']) - 1]['end_line']);
    }

    public function testPagination(): void
    {
        $searcher = new LogSearcher();
        $lines = self::lines(30, [3 => 'a', 10 => 'b', 20 => 'c']);

        $first = $searcher->search($lines, 'error', contextLines: 0, limit: 2);
        $this->assertSame(2, $first['returned_matches']);
        $this->assertTrue($first['has_more']);
        $this->assertFalse($first['total_is_exact']);

        $second = $searcher->search($lines, 'error', contextLines: 0, offset: 2, limit: 2);
        $this->assertSame(1, $second['returned_matches']);
        $this->assertSame(20, $second['matches'][0]['start_line']);
        $this->assertFalse($second['has_more']);
    }

    public function testRegexSearch(): void
    {
        $result = (new LogSearcher())->search(self::lines(10, [4 => 'code 42', 6 => 'code 7']), 'code \d{2}', regex: true, contextLines: 0);

        $this->assertSame(1, $result['returned_matches']);
        $this->assertSame('ERROR 4 code 42', $result['matches'][0]['text']);
    }

    public function testInvalidRegexIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new LogSearcher())->search(['a'], '(unclosed', regex: true);
    }

    public function testTooLongRegexIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new LogSearcher())->search(['a'], str_repeat('a', LogSearcher::MAX_PATTERN_LENGTH + 1), regex: true);
    }

    public function testCatastrophicRegexIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new LogSearcher())->search([str_repeat('a', 5000).'!'], '(a+)+$', regex: true);
    }

    public function testEmptySearchIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new LogSearcher())->search(['a'], '');
    }

    public function testScanIsBounded(): void
    {
        $result = (new LogSearcher())->search(self::lines(1000, [900 => 'late']), 'error', maxScanBytes: 100);

        $this->assertTrue($result['truncated']);
        $this->assertFalse($result['total_is_exact']);
        $this->assertSame([], $result['matches']);
    }

    public function testResponseSizeIsBounded(): void
    {
        $lines = array_fill(0, 100, 'ERROR '.str_repeat('x', 100));

        $result = (new LogSearcher())->search($lines, 'error', contextLines: 0, limit: 50, maxResponseBytes: 500);

        $this->assertTrue($result['truncated']);
        $this->assertLessThan(10, $result['returned_matches']);
    }

    public function testHeadIsTruncated(): void
    {
        $head = (new LogSearcher())->head(self::lines(100), 50);

        $this->assertTrue($head['truncated']);
        $this->assertLessThanOrEqual(50, strlen($head['text']));
        $this->assertGreaterThan(0, $head['line_count']);
    }

    public function testHeadOfSmallLogIsComplete(): void
    {
        $head = (new LogSearcher())->head(['a', 'b']);

        $this->assertFalse($head['truncated']);
        $this->assertSame("a\nb\n", $head['text']);
    }
}
