<?php

use App\Models\ApprovalRequest;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';

beforeEach(function () {
    seedRoles();
    Storage::fake('local');
    $this->project = makeProject('Purchasing');
    $this->author = makeUserWithRole('requester');
    $this->signer = makeUserWithRole('approver');
    $this->director = makeUserWithRole('supplier');
    foreach ([$this->author, $this->signer, $this->director] as $actor) {
        $actor->projects()->attach($this->project);
    }
});

test('manual expense wizard persists exact items route payment schedule and attachments once', function (bool $prepay) {
    [$bot, $state] = flowBot($this->author);
    $dialog = flowDialog('expense');
    $dialog->start($bot);
    dialogInput($dialog, $bot, $state, 'handleProject', callback: 'proj:'.$this->project->id);
    dialogInput($dialog, $bot, $state, 'handleCurrency', callback: 'cur:USD');
    dialogInput($dialog, $bot, $state, 'handleTransactionType', callback: 'tx:bank');
    dialogInput($dialog, $bot, $state, 'handleSupplier', 'Independent Vendor');
    dialogInput($dialog, $bot, $state, 'handleDeadline', callback: 'dl_tomorrow');
    dialogInput($dialog, $bot, $state, 'handleItemName', 'Equipment');
    dialogInput($dialog, $bot, $state, 'handleItemDesc', 'Description');
    dialogInput($dialog, $bot, $state, 'handleItemPrice', '5.25');
    dialogInput($dialog, $bot, $state, 'handleItemQty', '2');
    dialogInput($dialog, $bot, $state, 'handleItemName', callback: 'item:done');
    dialogInput($dialog, $bot, $state, 'handlePrepayment', callback: $prepay ? 'prepay:yes' : 'prepay:no');
    if ($prepay) {
        dialogInput($dialog, $bot, $state, 'handleTranchesCount', '2');
        foreach (['50%', '5.25'] as $amount) {
            dialogInput($dialog, $bot, $state, 'handleTrancheAmount', $amount);
            dialogInput($dialog, $bot, $state, 'handleTrancheDate', today()->addDay()->format('d.m.Y'));
            dialogInput($dialog, $bot, $state, 'handleTrancheComment', 'Agreed payment');
        }
    }
    dialogInput($dialog, $bot, $state, 'handleApprover', callback: 'apr:'.$this->signer->id);
    dialogInput($dialog, $bot, $state, 'handleApprover', callback: 'apr:done');
    $state->document = new \SergiX44\Nutgram\Telegram\Types\Media\Document;
    $state->document->file_id = 'supporting-document';
    $state->document->file_name = 'invoice.pdf';
    $state->document->mime_type = 'application/pdf';
    dialogInput($dialog, $bot, $state, 'handleAttachment');
    dialogInput($dialog, $bot, $state, 'handleAttachment', callback: 'attach:skip');
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'confirm:yes');
    $dialog->handleConfirm($bot);
    $request = ApprovalRequest::sole();
    expect($dialog->ended)->toBeTrue()->and($request->total_price)->toBe('10.50')
        ->and($request->items()->sole()->quantity)->toBe(2.0)
        ->and($request->approvals()->sole()->approver_id)->toBe($this->signer->id)
        ->and($request->attachments()->sole()->telegram_file_id)->toBe('supporting-document')
        ->and($request->tranches()->count())->toBe($prepay ? 2 : 1);
})->with([false, true]);

test('supply wizard persists unpriced items and supplier route once', function (string $deadline) {
    [$bot, $state] = flowBot($this->author);
    $dialog = flowDialog('create_supply');
    $dialog->start($bot);
    dialogInput($dialog, $bot, $state, 'handleProject', callback: 'proj:'.$this->project->id);
    dialogInput($dialog, $bot, $state, 'handleItemName', 'Materials');
    dialogInput($dialog, $bot, $state, 'handleItemDesc', '-');
    dialogInput($dialog, $bot, $state, 'handleItemQty', '3.125');
    dialogInput($dialog, $bot, $state, 'handleItemName', callback: 'item:done');
    dialogInput($dialog, $bot, $state, 'handleDeadline', callback: $deadline);
    dialogInput($dialog, $bot, $state, 'handleSummaryAction', callback: 'supply:attach');
    dialogInput($dialog, $bot, $state, 'handleAttachment', callback: 'attach:done');
    dialogInput($dialog, $bot, $state, 'handleSummaryAction', callback: 'confirm:yes');
    $dialog->handleConfirm($bot);
    $request = ApprovalRequest::sole();
    expect($dialog->ended)->toBeTrue()->and($request->type)->toBe('supply')
        ->and($request->total_price)->toBeNull()->and($request->items()->sole()->quantity)->toBe(3.125)
        ->and($request->approvals()->pluck('approver_id')->all())->toBe([$this->signer->id, $this->director->id]);
})->with(['dl_today', 'dl_tomorrow', 'dl_15d', 'dl_1m']);

test('a second supply wizard does not copy the first wizard attachments', function () {
    [$bot, $state] = flowBot($this->author);
    foreach ([true, false] as $withAttachment) {
        $dialog = flowDialog('create_supply');
        $dialog->start($bot);
        $dialog->projectId = $this->project->id;
        $dialog->deadlineDate = today()->toDateString();
        $dialog->items = [['name' => 'Materials', 'quantity' => 1]];
        dialogInput($dialog, $bot, $state, 'handleSummaryAction', callback: 'supply:attach');
        if ($withAttachment) {
            $state->document = new \SergiX44\Nutgram\Telegram\Types\Media\Document;
            $state->document->file_id = 'first-dialog-invoice';
            $state->document->file_name = 'invoice.pdf';
            $state->document->mime_type = 'application/pdf';
            dialogInput($dialog, $bot, $state, 'handleAttachment');
            $state->document = null;
        }
        dialogInput($dialog, $bot, $state, 'handleAttachment', callback: 'attach:done');
        expect($dialog->attachmentFileIds)->toHaveCount($withAttachment ? 1 : 0);
    }
});

test('the supply project picker only lists active projects', function (string $role) {
    $inactive = makeProject('Inactive project');
    $inactive->update(['is_active' => false]);
    $author = makeUserWithRole($role);
    $author->projects()->attach([$this->project->id, $inactive->id]);
    [$bot, $state] = flowBot($author);

    flowDialog('create_supply')->start($bot);

    $rows = end($state->messages)['reply_markup']->inline_keyboard;
    $labels = array_map(fn ($row) => $row[0]->text, $rows);
    expect($labels)->toContain($this->project->name)->not->toContain($inactive->name);
})->with(['admin', 'requester']);

test('Telegram request wizards cap attachment count and size and ignore duplicate file IDs', function (string $kind) {
    [$bot, $state] = flowBot($this->author);
    $dialog = flowDialog($kind);
    $dialog->projectId = $this->project->id;
    $state->document = new \SergiX44\Nutgram\Telegram\Types\Media\Document;
    $state->document->file_name = 'invoice.pdf';
    $state->document->mime_type = 'application/pdf';
    $state->document->file_size = 15 * 1024 * 1024 + 1;
    $state->document->file_id = 'oversized';
    dialogInput($dialog, $bot, $state, 'handleAttachment');
    expect($dialog->attachmentFileIds)->toBeEmpty();
    $state->document->file_size--;
    foreach (range(1, 21) as $number) {
        $state->document->file_id = 'fixture-'.$number;
        dialogInput($dialog, $bot, $state, 'handleAttachment');
        dialogInput($dialog, $bot, $state, 'handleAttachment');
    }
    expect(array_column($dialog->attachmentFileIds, 'file_id'))->toBe(
        array_map(fn ($number) => 'fixture-'.$number, range(1, 20)),
    );
})->with(['expense', 'create_supply']);

test('item input rejects invalid ranges without advancing or adding an item', function (string $method, string $value) {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog('expense');
    $dialog->currency = 'USD';
    $dialog->currentItemPrice = 1;
    dialogInput($dialog, $bot, $state, $method, $value);
    expect($dialog->items)->toBeEmpty()->and($dialog->recordedStep)->toBeNull()->and($state->messages)->not->toBeEmpty();
})->with([
    ['handleItemPrice', 'bad'], ['handleItemPrice', '-1'], ['handleItemPrice', '1000000001'], ['handleItemPrice', '1.001'],
    ['handleItemQty', 'bad'], ['handleItemQty', '0'], ['handleItemQty', '100000001'], ['handleItemQty', '1.0001'],
    ['handleTranchesCount', '1'], ['handleTranchesCount', '1.1'], ['handleTrancheAmount', '101%'], ['handleTrancheAmount', '0%'], ['handleTrancheAmount', '1.001'],
]);

test('creation steps permit text cancellation before any state mutation', function (string $kind, string $method) {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog($kind);
    dialogInput($dialog, $bot, $state, $method, '/cancel');
    expect($dialog->ended)->toBeTrue()->and(ApprovalRequest::count())->toBe(0);
})->with([
    ['expense', 'handleProject'], ['expense', 'handleCurrency'], ['expense', 'handleTransactionType'], ['expense', 'handleSupplier'], ['expense', 'handleDeadline'],
    ['expense', 'handleItemName'], ['expense', 'handleItemDesc'], ['expense', 'handleItemPrice'], ['expense', 'handleItemQty'], ['expense', 'handlePrepayment'],
    ['expense', 'handleTranchesCount'], ['expense', 'handleTrancheAmount'], ['expense', 'handleTrancheDate'], ['expense', 'handleTrancheComment'], ['expense', 'handleApprover'], ['expense', 'handleAttachment'], ['expense', 'handleConfirm'],
    ['create_supply', 'handleItemName'], ['create_supply', 'handleItemDesc'], ['create_supply', 'handleItemQty'], ['create_supply', 'handleExcelUpload'], ['create_supply', 'handleDeadline'], ['create_supply', 'handleSummaryAction'], ['create_supply', 'handleAttachment'],
]);

test('impossible calendar dates do not advance a creation step', function (string $kind, string $method) {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog($kind);
    dialogInput($dialog, $bot, $state, $method, '31.02.2030');
    expect($dialog->recordedStep)->toBeNull()->and($state->messages)->not->toBeEmpty();
})->with([['expense', 'handleDeadline'], ['expense', 'handleTrancheDate'], ['create_supply', 'handleDeadline'], ['supply', 'handleDeadline'], ['supply', 'handleFactualDelivery'], ['supply', 'handleTrancheDate']]);

test('Excel upload handles decoded rows empty sheets and conversion failures while cleaning temporary files', function (string $kind, string $outcome) {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog($kind);
    $dialog->currency = 'USD';
    $dialog->projectId = $this->project->id;
    $state->document = new \SergiX44\Nutgram\Telegram\Types\Media\Document;
    $state->document->file_id = 'spreadsheet';
    $state->document->file_name = $outcome === 'failure' ? 'items.xlsx' : 'items.csv';
    $temp = tempnam(sys_get_temp_dir(), 'teg-import-');
    file_put_contents($temp, $outcome === 'valid' ? "name;description;quantity;price\nImported equipment;Imported;0.5;0.29\n" : ($outcome === 'empty' ? "name;quantity;price\n" : 'Invalid workbook'));
    $this->mock(\App\Services\TelegramFileCache::class)->shouldReceive('temporaryCopy')->once()->andReturn($temp);
    dialogInput($dialog, $bot, $state, 'handleExcelUpload');
    expect(is_file($temp))->toBeFalse();
    if ($outcome === 'valid') {
        expect($dialog->items)->toHaveCount(1)->and($dialog->items[0]['name'])->toBe('Imported equipment');
        if ($kind === 'expense') {
            expect($dialog->items[0]['total_price'])->toBe(0.15);
        }
    } else {
        expect($dialog->items)->toBeEmpty()->and($dialog->recordedStep)->toBe('handleItemName');
    }
})->with(['expense', 'create_supply'])->with(['valid', 'empty', 'failure']);

test('supplier selection accepts an existing match or an explicitly new name', function (bool $new) {
    $supplier = \App\Models\Supplier::create(['name' => 'Matched Vendor', 'inn' => '123']);
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog('expense');
    dialogInput($dialog, $bot, $state, 'handleSupplier', 'Matched');
    expect($dialog->supplier_name)->toBe('Matched');
    dialogInput($dialog, $bot, $state, 'handleSupplier', callback: $new ? 'sup:new' : 'sup:'.$supplier->id);
    expect($dialog->recordedStep)->toBe('handleDeadline')->and($dialog->supplier_id)->not->toBeNull();
})->with([true, false]);

test('prepayment mismatch retains earlier payments rather than accepting inconsistent totals', function () {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog('expense');
    $dialog->currency = 'USD';
    $dialog->items = [['name' => 'Item', 'quantity' => 1, 'price_per_unit' => 10, 'total_price' => 10]];
    $dialog->totalTranches = 2;
    foreach ([2, 3] as $amount) {
        dialogInput($dialog, $bot, $state, 'handleTrancheAmount', (string) $amount);
        dialogInput($dialog, $bot, $state, 'handleTrancheDate', today()->addDay()->format('d.m.Y'));
        dialogInput($dialog, $bot, $state, 'handleTrancheComment', 'Reason');
    }
    expect($dialog->tranches)->toHaveCount(1)->and($dialog->recordedStep)->toBe('handleTrancheAmount');
});

test('PDF creation imports decoded metadata selects suppliers and preserves source attachment', function (string $issue) {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog('expense');
    $dialog->start($bot, 'pdf');
    $state->document = new \SergiX44\Nutgram\Telegram\Types\Media\Document;
    $state->document->file_id = 'pdf-file';
    $state->document->file_name = 'contract.pdf';
    $state->document->mime_type = 'application/pdf';
    $temp = tempnam(sys_get_temp_dir(), 'teg-pdf-');
    file_put_contents($temp, 'pdf');
    $this->mock(\App\Services\TelegramFileCache::class)->shouldReceive('temporaryCopy')->once()->andReturn($temp);
    $parsed = new \App\Services\PdfImport\ParsedPaymentRequest('Договор', '123', '01.10.2026', $issue === 'amount' ? null : 10.0, null, 'USD', 50.0, [], [], [], []);
    $supplier = ['name' => 'Parsed vendor', 'inn' => '123456789'];
    if ($issue === 'existing') {
        \App\Models\Supplier::create(['name' => 'Parsed vendor']);
    }
    if ($issue === 'inn') {
        \App\Models\Supplier::create(['name' => 'Old vendor name', 'inn' => '123456789']);
    }
    $analysis = ['parsed' => $parsed, 'match' => ['project' => $issue === 'project' ? null : $this->project, 'supplier_party' => $issue === 'supplier' ? null : $supplier]];
    $this->mock(\App\Services\PdfImport\PaymentRequestPdfImportService::class)->shouldReceive('analyze')->once()->andReturn($analysis);
    dialogInput($dialog, $bot, $state, 'handlePdfUpload');
    expect(is_file($temp))->toBeFalse();
    if (in_array($issue, ['project', 'supplier', 'amount', 'existing'])) {
        expect($dialog->recordedStep)->toBe('handleProject')->and($dialog->items)->toBeEmpty();

        return;
    }
    expect($dialog->recordedStep)->toBe('handleApprover')->and($dialog->items[0]['total_price'])->toBe(10.0)->and($dialog->attachmentFileIds[0]['file_id'])->toBe('pdf-file')
        ->and(\App\Models\Supplier::where('inn', '123456789')->count())->toBe($issue === 'inn' ? 1 : 0)
        ->and($dialog->supplier_name)->toBe($issue === 'inn' ? 'Old vendor name' : 'Parsed vendor')
        ->and($dialog->supplier_inn)->toBe($issue === 'existing' ? null : '123456789');
    // Analysis proposes metadata; it must not insert suppliers or fill an existing row's INN.
    expect(\App\Models\Supplier::count())->toBe(in_array($issue, ['existing', 'inn']) ? 1 : 0);
})->with(['valid', 'project', 'supplier', 'amount', 'existing', 'inn']);

test('creation callbacks ignore unrelated actions and text prompts retain current step', function (string $method, string $value, bool $callback) {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog('expense');
    dialogInput($dialog, $bot, $state, $method, $callback ? null : $value, $callback ? $value : null);
    expect($dialog->recordedStep)->toBeNull()->and(ApprovalRequest::count())->toBe(0);
})->with([
    ['handleProject', 'unrelated', true], ['handleCurrency', 'unrelated', true], ['handleTransactionType', 'unrelated', true], ['handleSupplier', 'unrelated', true], ['handleDeadline', 'unrelated', true], ['handleItemName', 'unrelated', true], ['handleApprover', 'unrelated', true], ['handleAttachment', 'unrelated', true], ['handleConfirm', 'unrelated', true],
    ['handleProject', 'What?', false], ['handleCurrency', 'What?', false], ['handleTransactionType', 'What?', false], ['handlePrepayment', 'What?', false], ['handleApprover', 'What?', false], ['handleConfirm', 'What?', false], ['handleSupplier', '', false], ['handleItemName', '', false], ['handleTrancheAmount', '', false], ['handleTrancheComment', '', false], ['handleExcelUpload', '', false], ['handlePdfUpload', '', false], ['handleAttachment', '', false],
]);

test('creation project picker handles administrators empty access and unlinked accounts', function (string $kind, string $actorKind) {
    $actor = $actorKind === 'admin' ? makeUserWithRole('admin') : $this->author;
    [$bot,$state] = flowBot($actor);
    $dialog = flowDialog($kind);
    if ($actorKind === 'empty') {
        $actor->projects()->detach();
    }if ($actorKind === 'unlinked') {
        $actor->update(['telegram_id' => null]);
    }
    $dialog->start($bot);
    expect($dialog->ended)->toBe(in_array($actorKind, ['empty', 'unlinked']))->and($dialog->recordedStep)->toBe(in_array($actorKind, ['empty', 'unlinked']) ? null : 'handleProject');
})->with(['expense', 'create_supply'])->with(['admin', 'empty', 'unlinked', 'requester']);

test('supply creation unknown callbacks never create or advance a request', function (string $method) {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog('create_supply');
    dialogInput($dialog, $bot, $state, $method, callback: 'unrelated');
    expect($dialog->recordedStep)->toBeNull()->and(ApprovalRequest::count())->toBe(0);
})->with(['handleProject', 'handleItemName', 'handleDeadline', 'handleAttachment', 'handleSummaryAction']);

test('supply final confirmation can retry after temporarily unavailable signers', function () {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog('create_supply');
    $dialog->projectId = $this->project->id;
    $dialog->items = [['name' => 'Material', 'description' => 'Required material', 'quantity' => 1]];
    $dialog->deadlineDate = today()->addDay()->format('Y-m-d H:i:s');
    $this->signer->projects()->detach();
    $this->director->projects()->detach();
    dialogInput($dialog, $bot, $state, 'handleSummaryAction', callback: 'confirm:yes');
    expect(ApprovalRequest::count())->toBe(0)->and($dialog->ended)->toBeFalse();
    $this->director->projects()->attach($this->project);
    $dialog->handleSummaryAction($bot);
    expect(ApprovalRequest::count())->toBe(1)->and($dialog->ended)->toBeTrue();
});

test('supply project selection denies a project removed between menu and callback', function () {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog('create_supply');
    $dialog->start($bot);
    $this->author->projects()->detach();
    $dialog->recordedStep = null;
    dialogInput($dialog, $bot, $state, 'handleProject', callback: 'proj:'.$this->project->id);
    expect($dialog->projectId)->toBeNull()->and($dialog->recordedStep)->toBeNull();
});

test('PDF import returns to manual creation after extraction failure and deletes temporary files', function () {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog('expense');
    $temp = tempnam(sys_get_temp_dir(), 'teg-pdf-');
    file_put_contents($temp, 'invalid pdf');
    $state->document = new \SergiX44\Nutgram\Telegram\Types\Media\Document;
    $state->document->file_id = 'pdf-file';
    $state->document->file_name = 'document.pdf';
    $this->mock(\App\Services\TelegramFileCache::class)->shouldReceive('temporaryCopy')->once()->andReturn($temp);
    $this->mock(\App\Services\PdfImport\PaymentRequestPdfImportService::class)->shouldReceive('analyze')->once()->andThrow(new RuntimeException('Extraction failed'));
    $dialog->handlePdfUpload($bot);
    expect($dialog->recordedStep)->toBe('handleProject')->and(is_file($temp))->toBeFalse()->and($dialog->items)->toBeEmpty();
});

test('PDF creation cannot continue after user linkage or project access is lost', function (bool $unlinked) {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog('expense');
    $state->document = new \SergiX44\Nutgram\Telegram\Types\Media\Document;
    $state->document->file_id = 'pdf-file';
    $state->document->file_name = 'document.pdf';
    if ($unlinked) {
        $this->author->update(['telegram_id' => null]);
    } else {
        $this->author->projects()->detach();
    }
    $dialog->handlePdfUpload($bot);
    expect($dialog->ended)->toBeTrue()->and($dialog->items)->toBeEmpty();
})->with([true, false]);

test('creation buttons can switch to Excel and valid calendar text can set deadlines', function (string $kind) {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog($kind);
    $dialog->projectId = $this->project->id;
    dialogInput($dialog, $bot, $state, 'handleItemName', callback: 'item:excel');
    expect($dialog->recordedStep)->toBe('handleExcelUpload');
    $dialog->items = [['name' => 'Item', 'description' => 'Required', 'quantity' => 1, 'price_per_unit' => 1, 'total_price' => 1]];
    dialogInput($dialog, $bot, $state, 'handleDeadline', today()->addDays(3)->format('d.m.Y'));
    expect(substr($dialog->deadlineDate, 0, 10))->toBe(today()->addDays(3)->toDateString());
})->with(['expense', 'create_supply']);

test('spreadsheet reader selection supports legacy XLS and OpenDocument headings', function (string $filename, string $type) {
    expect(\App\Imports\ApprovalItemsImport::readerType($filename))->toBe($type);
})->with([['items.xls', \Maatwebsite\Excel\Excel::XLS], ['items.ods', \Maatwebsite\Excel\Excel::ODS]]);

test('creation handlers defer raw global cancellation to the owning conversation', function (string $kind, string $method) {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog($kind);
    dialogInput($dialog, $bot, $state, $method, callback: 'global:cancel');
    expect($dialog->recordedStep)->toBeNull()->and(ApprovalRequest::count())->toBe(0);
})->with([['expense', 'handleProject'], ['expense', 'handleCurrency'], ['expense', 'handleTransactionType'], ['expense', 'handleDeadline'], ['expense', 'handlePrepayment'], ['expense', 'handleApprover'], ['expense', 'handleConfirm'], ['create_supply', 'handleProject'], ['create_supply', 'handleDeadline'], ['create_supply', 'handleSummaryAction']]);
test('expense deadlines accept each preset and reject past calendar input', function (string $choice) {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog('expense');
    $dialog->projectId = $this->project->id;
    dialogInput($dialog, $bot, $state, 'handleDeadline', $choice === 'past' ? '01.01.2000' : null, $choice === 'past' ? null : $choice);
    expect($dialog->deadlineDate !== null)->toBe($choice !== 'past');
})->with(['dl_today', 'dl_15d', 'dl_1m', 'past']);
test('creation refuses past tranche dates and missing project access', function () {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog('expense');
    dialogInput($dialog, $bot, $state, 'handleTrancheDate', '01.01.2000');
    expect($dialog->currentTrancheDate)->toBeNull();
    $this->author->projects()->detach();
    dialogInput($dialog, $bot, $state, 'handleProject', callback: 'proj:'.$this->project->id);
    expect($dialog->projectId)->toBeNull();
});
test('creation requires at least one eligible signer and handles unavailable routes', function (bool $unavailable) {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog('expense');
    $dialog->projectId = $this->project->id;
    if ($unavailable) {
        $this->signer->projects()->detach();
        $this->director->projects()->detach();
    }
    dialogInput($dialog, $bot, $state, 'handleApprover', callback: 'apr:done');
    expect($dialog->ended)->toBe($unavailable)->and($dialog->approvers)->toBeEmpty();
})->with([true, false]);
test('unlinked accounts cannot finish either creation wizard', function (string $kind) {
    [$bot,$state] = flowBot($this->author);
    $dialog = flowDialog($kind);
    $this->author->update(['telegram_id' => null]);
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'confirm:yes');
    expect($dialog->ended)->toBeTrue()->and(ApprovalRequest::count())->toBe(0);
})->with(['expense', 'create_supply']);
test('administrators can select active projects in the supply wizard', function () {
    [$bot,$state] = flowBot(makeUserWithRole('admin'));
    $dialog = flowDialog('create_supply');
    dialogInput($dialog, $bot, $state, 'handleProject', callback: 'proj:'.$this->project->id);
    expect($dialog->projectId)->toBe($this->project->id)->and($dialog->recordedStep)->toBe('handleItemName');
});
