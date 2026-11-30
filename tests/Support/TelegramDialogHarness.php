<?php

use App\Models\User;
use App\Telegram\Conversations\AdminPanel;
use App\Telegram\Conversations\FinancePanel;
use App\Telegram\Conversations\MyApprovals;
use App\Telegram\Conversations\RegisterUser;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Inline\CallbackQuery;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

trait RecordsDialogState
{
    public ?string $recordedStep = null;

    public bool $ended = false;

    protected function next(string $step, mixed $type = null): static
    {
        $this->recordedStep = $step;

        return $this;
    }

    protected function end(): void
    {
        $this->closing(app(Nutgram::class));
        $this->ended = true;
    }
}

function flowDialog(string $name): object
{
    return match ($name) {
        'reject' => new class extends \App\Telegram\Conversations\RejectRequest
        {
            use RecordsDialogState;
        },
        'add_approver' => new class extends \App\Telegram\Conversations\AddApprover
        {
            use RecordsDialogState;
        },
        'comment' => new class extends \App\Telegram\Conversations\ApproveComment
        {
            use RecordsDialogState;
        },
        'cancel_supply' => new class extends \App\Telegram\Conversations\CancelSupplyRequest
        {
            use RecordsDialogState;
        },
        'broadcast' => new class extends \App\Telegram\Conversations\BroadcastNotification
        {
            use RecordsDialogState;
        },
        'recover' => new class extends \App\Telegram\Conversations\RecoverApprovalRoute
        {
            use RecordsDialogState;
        },
        'edit_rejected' => new class extends \App\Telegram\Conversations\EditRejectedRequest
        {
            use RecordsDialogState;
        },
        'expense' => new class extends \App\Telegram\Conversations\CreateApprovalRequest
        {
            use RecordsDialogState;
        },
        'create_supply' => new class extends \App\Telegram\Conversations\CreateSupplyRequest
        {
            use RecordsDialogState;
        },
        'stats' => new class extends \App\Telegram\Conversations\ViewStats
        {
            use RecordsDialogState;
        },
        'requests' => new class extends \App\Telegram\Conversations\MyRequests
        {
            use RecordsDialogState;
        },
        'finance' => new class extends FinancePanel
        {
            use RecordsDialogState;
        },
        'approvals' => new class extends MyApprovals
        {
            use RecordsDialogState;
        },
        'admin' => new class extends AdminPanel
        {
            use RecordsDialogState;
        },
        'registration' => new class extends RegisterUser
        {
            use RecordsDialogState;

            public function __construct()
            {
                $this->title = 'Test position';
            }
        },
        'payment' => new class extends \App\Telegram\Conversations\ManagePayment
        {
            use RecordsDialogState;
        },
        'supply' => new class extends \App\Telegram\Conversations\ConvertSupplyRequest
        {
            use RecordsDialogState;
        },
        'document' => new class extends \App\Telegram\Conversations\CreateManagementDocument
        {
            use RecordsDialogState;
        },
    };
}

function flowBot(User $actor): array
{
    $state = (object) ['callback' => null, 'text' => '', 'messages' => [], 'documents' => [], 'document' => null, 'failDocument' => false, 'photo' => null, 'contact' => null, 'photos' => [], 'failPhoto' => false];
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('messageThreadId')->andReturnNull();
    $bot->shouldReceive('userId')->andReturn($actor->telegram_id);
    $bot->shouldReceive('chatId')->andReturn($actor->telegram_id);
    $bot->shouldReceive('isCallbackQuery')->andReturnUsing(fn () => $state->callback !== null);
    $bot->shouldReceive('message')->andReturnUsing(function () use ($state) {
        $message = new Message;
        $message->text = $state->text;
        $message->document = $state->document;
        $message->photo = $state->photo;
        $message->contact = $state->contact;
        $message->message_id = 1;

        return $message;
    });
    $bot->shouldReceive('callbackQuery')->andReturnUsing(function () use ($state) {
        $callback = new CallbackQuery;
        $callback->id = 'fixture-callback';
        $callback->data = $state->callback;
        $callback->message = new Message;
        $callback->message->message_id = 1;

        return $callback;
    });
    $bot->shouldReceive('answerCallbackQuery', 'editMessageReplyMarkup')->andReturnNull()->byDefault();
    $bot->shouldReceive('sendRequest')->with('answerCallbackQuery', ['callback_query_id' => 'fixture-callback'], ['timeout' => 1.5, 'connect_timeout' => 1.5])->andReturnTrue()->byDefault();
    $bot->shouldReceive('sendMessage')->andReturnUsing(function (...$args) use ($state) {
        $text = $args['text'] ?? $args[0] ?? '';
        $keyboard = null;
        foreach ($args as $arg) {
            if ($arg instanceof \SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup) {
                $keyboard = $arg;
            }
        }
        $state->messages[] = ['text' => $text, 'reply_markup' => $keyboard];
    });
    $bot->shouldReceive('sendDocument')->andReturnUsing(function (...$args) use ($state) {
        if ($state->failDocument) {
            throw new RuntimeException('Telegram unavailable');
        } $state->documents[] = $args;
    });
    $bot->shouldReceive('sendPhoto')->andReturnUsing(function (...$args) use ($state) {
        if ($state->failPhoto) {
            throw new RuntimeException('Telegram photo delivery unavailable');
        }
        $state->photos[] = $args;
    });
    app()->instance(Nutgram::class, $bot);

    return [$bot, $state];
}

function dialogInput(object $dialog, object $bot, object $state, string $method, ?string $text = null, ?string $callback = null): void
{
    $state->text = $text ?? '';
    $state->callback = $callback;
    $dialog->$method($bot);
}

/** Stand in for Nutgram's conversation storage boundary when testing routing. */
function dialogRouteTarget(Nutgram $bot, string $class): object
{
    $target = new class extends \SergiX44\Nutgram\Conversations\Conversation
    {
        public bool $started = false;

        public array $received = [];

        public function __invoke(Nutgram $bot, ...$parameters): mixed
        {
            $this->started = true;
            $this->received = $parameters;

            return null;
        }
    };
    $container = Mockery::mock(\SergiX44\Container\Container::class);
    $container->shouldReceive('get')->once()->with($class)->andReturn($target);
    $bot->shouldReceive('getContainer')->andReturn($container);

    return $target;
}
