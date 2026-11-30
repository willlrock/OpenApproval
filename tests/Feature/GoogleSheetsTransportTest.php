<?php

use App\Models\ApprovalRequest;
use App\Services\GoogleSheetsService;
use Google\Client as GoogleClient;
use Google\Service\Sheets as GoogleSheets;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Revolution\Google\Sheets\Facades\Sheets;
use Revolution\Google\Sheets\SheetsClient;

test('Sheets integration quotes sheet names and sends one complete row on a retry', function () {
    seedRoles();
    config(['google_sheets.spreadsheet_id' => 'test-sheet', 'google_sheets.sheet_name' => "Finance's November"]);
    $request = ApprovalRequest::create([
        'type' => 'approval', 'name' => 'Payment fixture', 'status' => 'approved',
        'applicant_id' => makeUserWithRole('requester')->id, 'project_id' => makeProject()->id,
    ]);
    $response = fn (array $body) => new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    $history = [];
    $http = HandlerStack::create(new MockHandler([
        $response(['valueRanges' => [['values' => [['ID']]]]]),
        $response(['updates' => ['updatedRows' => 1]]),
        $response(['valueRanges' => [['values' => [['ID'], [], [$request->id]]]]]),
        $response(['updatedRows' => 1]),
        $response(['valueRanges' => [['values' => [['ID'], [$request->id], [(string) $request->id]]]]]),
    ]));
    $http->push(Middleware::history($history));
    $client = new GoogleClient;
    $client->setHttpClient(new Client(['handler' => $http]));
    Sheets::swap((new SheetsClient)->setService(new GoogleSheets($client)));

    GoogleSheetsService::append($request);
    $request->update(['status' => 'paid']);
    GoogleSheetsService::append($request);

    expect($history)->toHaveCount(4);
    $get = $history[0]['request'];
    $append = $history[1]['request'];
    $update = $history[3]['request'];
    expect($get->getMethod())->toBe('GET')
        ->and(rawurldecode((string) $get->getUri()))->toContain("'Finance''s November'!A:A")
        ->and(rawurldecode((string) $append->getUri()))->toContain("'Finance''s November'!A:H:append")
        ->and($update->getMethod())->toBe('PUT')
        ->and(rawurldecode((string) $update->getUri()))->toContain("/values/'Finance''s November'!A3:H3")
        ->and($update->getUri()->getQuery())->toContain('valueInputOption=RAW');
    $body = json_decode((string) $update->getBody(), true, flags: JSON_THROW_ON_ERROR);
    expect($body['values'][0])->toHaveCount(8)
        ->and($body['values'][0][3])->toBe('')
        ->and($body['values'][0][4])->toBe('')
        ->and($body['values'][0][6])->toBe('paid');

    expect(fn () => GoogleSheetsService::append($request))->toThrow(RuntimeException::class, 'duplicate rows');
    expect($history)->toHaveCount(5)->and($history[4]['request']->getMethod())->toBe('GET');
});
