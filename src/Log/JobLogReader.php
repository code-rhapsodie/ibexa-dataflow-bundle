<?php

declare(strict_types=1);

namespace CodeRhapsodie\IbexaDataflowBundle\Log;

use CodeRhapsodie\DataflowBundle\Entity\Job;

/**
 * Reads the log of a job line by line, whether it is kept in memory or in a stream.
 */
final readonly class JobLogReader
{
    /**
     * @return iterable<string>
     */
    public function lines(Job $job): iterable
    {
        $exceptions = $job->getExceptions() ?? [];
        if ($exceptions !== []) {
            foreach ($exceptions as $entry) {
                $text = preg_replace('~#\d+~', "\n$0", (string) $entry);
                yield from explode("\n", (string) $text);
            }

            return;
        }

        $stream = method_exists($job, 'getStreamExceptions') ? $job->getStreamExceptions() : null;
        if (!is_resource($stream)) {
            return;
        }

        if (stream_get_meta_data($stream)['seekable']) {
            rewind($stream);
        }

        while (($line = fgets($stream)) !== false) {
            yield $line;
        }
    }
}
