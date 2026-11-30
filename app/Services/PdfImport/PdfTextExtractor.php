<?php

namespace App\Services\PdfImport;

use RuntimeException;
use Symfony\Component\Process\Process;

class PdfTextExtractor
{
    public function extract(string $path): string
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('PDF file is not readable.');
        }

        $maxFileSize = (int) config('pdf_import.max_file_size');
        if ($maxFileSize > 0 && filesize($path) > $maxFileSize) {
            throw new RuntimeException('PDF file is too large for import.');
        }

        $process = new Process([
            (string) config('pdf_import.pdftotext_binary', 'pdftotext'),
            '-layout',
            '-enc',
            'UTF-8',
            $path,
            '-',
        ]);
        $process->setTimeout((int) config('pdf_import.timeout', 30));
        $process->disableOutput();
        $limit = max(1, (int) config('pdf_import.max_text_size', 4 * 1024 * 1024));
        $text = $errorOutput = '';
        $limitExceeded = false;
        try {
            $process->run(function (string $type, string $chunk) use (&$text, &$errorOutput, &$limitExceeded, $limit): void {
                if ($type === Process::ERR) {
                    $errorOutput .= substr($chunk, 0, max(0, 4096 - strlen($errorOutput)));

                    return;
                }
                if (strlen($text) + strlen($chunk) > $limit) {
                    $limitExceeded = true;
                    throw new RuntimeException('PDF text layer is too large for import.');
                }
                $text .= $chunk;
            });
        } finally {
            if ($limitExceeded) {
                $process->stop(0);
            }
        }

        if (! $process->isSuccessful()) {
            throw new RuntimeException(trim($errorOutput) ?: 'Failed to extract PDF text.');
        }

        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (trim($text) === '') {
            throw new RuntimeException('PDF text layer is empty.');
        }

        return $text;
    }
}
