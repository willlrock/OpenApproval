<?php

use App\Services\PdfImport\PdfTextExtractor;
use App\Services\SignatureCleanerService;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
});
function processorFixture(string $body): string
{
    $path = Storage::disk('local')->path('processor-'.bin2hex(random_bytes(4)));
    file_put_contents($path, "#!/bin/sh\n".$body);
    chmod($path, 0700);

    return $path;
}
test('pdf extraction normalizes text and diagnoses external failures', function (string $outcome) {
    $input = Storage::disk('local')->path('document.pdf');
    file_put_contents($input, '%PDF fixture');
    $body = match ($outcome) {
        'text' => "printf 'Invoice\\r\\nUSD 10\\rEnd'",'empty' => "printf '   '",'error' => "echo invalid-pdf >&2\nexit 1",'silent' => 'exit 2'
    };
    config(['pdf_import.pdftotext_binary' => processorFixture($body), 'pdf_import.max_file_size' => 1000]);
    $extractor = app(PdfTextExtractor::class);
    if ($outcome === 'text') {
        expect($extractor->extract($input))->toBe("Invoice\nUSD 10\nEnd");

        return;
    }
    expect(fn () => $extractor->extract($input))->toThrow(RuntimeException::class, match ($outcome) {
        'empty' => 'PDF text layer is empty.','error' => 'invalid-pdf',default => 'Failed to extract PDF text.'
    });
})->with(['text', 'empty', 'error', 'silent']);

test('pdf extraction stops rather than returning partial text when the output limit is exceeded', function () {
    $input = Storage::disk('local')->path('document.pdf');
    file_put_contents($input, '%PDF fixture');
    config([
        'pdf_import.pdftotext_binary' => processorFixture("printf 'Invoice 12345'"),
        'pdf_import.max_text_size' => 8,
    ]);

    expect(fn () => app(PdfTextExtractor::class)->extract($input))
        ->toThrow(RuntimeException::class, 'PDF text layer is too large for import.');
});
test('pdf extraction rejects missing or oversized inputs before launching tools', function (bool $missing) {
    $input = Storage::disk('local')->path('document.pdf');
    if (! $missing) {
        file_put_contents($input, 'oversized');
    }config(['pdf_import.max_file_size' => 1]);
    expect(fn () => app(PdfTextExtractor::class)->extract($input))->toThrow(RuntimeException::class, $missing ? 'PDF file is not readable.' : 'PDF file is too large for import.');
})->with([true, false]);
test('signature cleaner reports output absence process exit timeout and success', function (string $outcome) {
    $input = Storage::disk('local')->path('input.png');
    file_put_contents($input, 'input');
    $output = Storage::disk('local')->path('output.png');
    $body = match ($outcome) {
        'success' => 'printf output > "$3"','empty' => 'touch "$3"','timeout' => 'sleep 2','exit' => 'exit 1',default => 'exit 0'
    };
    config(['signature.python_bin' => processorFixture($body), 'signature.timeout' => 1]);
    expect(app(SignatureCleanerService::class)->clean($input, $output))->toBe($outcome === 'success');
})->with(['success', 'empty', 'timeout', 'exit', 'absent']);
test('signature cleaner rejects missing input and failed process startup', function (bool $missing) {
    $input = Storage::disk('local')->path('input.png');
    if (! $missing) {
        file_put_contents($input, 'input');
    }
    config(['signature.python_bin' => '/nonexistent/teg-python']);
    expect(app(SignatureCleanerService::class)->clean($input, $input.'.out'))->toBeFalse();
})->with([true, false]);

test('signature cleaner reports missing deployment script without starting a process', function () {
    $appRoot = app()->basePath();
    $isolated = Storage::disk('local')->path('isolated-root');
    mkdir($isolated);
    try {
        app()->setBasePath($isolated);
        expect(app(SignatureCleanerService::class)->clean('/missing/input', '/missing/output'))->toBeFalse();
    } finally {
        app()->setBasePath($appRoot);
    }
});

test('signature cleaner reports process startup exceptions as a recoverable failure', function () {
    $input = Storage::disk('local')->path('input.png');
    file_put_contents($input, 'signature');
    $process = Mockery::mock(\Symfony\Component\Process\Process::class);
    $process->shouldReceive('setTimeout')->once()->andReturnSelf();
    $process->shouldReceive('run')->once()->andThrow(new RuntimeException('Cannot start external process'));
    $service = new class($process) extends SignatureCleanerService
    {
        public function __construct(private \Symfony\Component\Process\Process $process) {}

        protected function makeProcess(array $command): \Symfony\Component\Process\Process
        {
            return $this->process;
        }
    };
    expect($service->clean($input, $input.'.out'))->toBeFalse();
});
