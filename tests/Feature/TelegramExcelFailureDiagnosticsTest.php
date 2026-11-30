<?php

use App\Exceptions\TelegramFileTransferException;
use App\Models\ApprovalRequest;
use App\Services\TelegramFileCache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';

beforeEach(function () {
    seedRoles();
    Storage::fake('local');
    $this->author = makeUserWithRole('requester');
    Log::spy();
});

test('Excel transport and parse failures retain existing items and expose the failing stage', function (string $kind, string $stage) {
    [$bot, $state] = flowBot($this->author);
    $dialog = flowDialog($kind);
    $dialog->currency = 'USD';
    $dialog->items = [['name' => 'Existing item', 'quantity' => 1, 'price_per_unit' => 3, 'total_price' => 3]];
    $before = $dialog->items;
    $state->document = new SergiX44\Nutgram\Telegram\Types\Media\Document;
    $state->document->file_id = 'private-file';
    $state->document->file_name = 'private-name.xlsx';
    $temp = null;
    $cache = $this->mock(TelegramFileCache::class);
    if ($stage === 'download') {
        $error = TelegramFileTransferException::fromFailure('get_file', 'Safe failure', new RuntimeException('credential-secret'));
        $cache->shouldReceive('temporaryCopy')->once()->andThrow($error);
    } else {
        $temp = tempnam(sys_get_temp_dir(), 'excel-diagnostic-');
        file_put_contents($temp, 'invalid workbook');
        $cache->shouldReceive('temporaryCopy')->once()->andReturn($temp);
        $this->mock(App\Services\RequestItemsTable::class)->shouldReceive('parse')->once()->andThrow(new RuntimeException('private-name.xlsx'));
    }
    dialogInput($dialog, $bot, $state, 'handleExcelUpload');
    expect($dialog->items)->toBe($before)->and($dialog->recordedStep)->toBe('handleItemName')
        ->and(ApprovalRequest::count())->toBe(0);
    if ($temp !== null) {
        expect(is_file($temp))->toBeFalse();
    }
    Log::shouldHaveReceived('log')->once()->withArgs(fn ($level, $event, $context) => $event === 'telegram.import_failed'
        && $context['import_stage'] === $stage
        && $context['import_operation'] === ($kind === 'expense' ? 'request.excel' : 'supply.excel')
        && ! str_contains(json_encode($context), 'credential-secret')
        && ! str_contains(json_encode($context), 'private-name')
        && ! str_contains(json_encode($context), 'private-file'));
})->with(['expense', 'create_supply'])->with(['download', 'parse']);
