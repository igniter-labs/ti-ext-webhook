<?php

declare(strict_types=1);

namespace IgniterLabs\Webhook\Tests\AutomationRules\Actions;

use Igniter\Automation\AutomationException;
use Igniter\Automation\Models\AutomationRule;
use Igniter\Automation\Models\RuleAction;
use IgniterLabs\Webhook\AutomationRules\Actions\SendWebhook;
use IgniterLabs\Webhook\Jobs\SafeCallWebhookJob as CallWebhookJob;
use Illuminate\Support\Facades\Queue;
use Mockery;

it('defines action details', function(): void {
    $details = (new SendWebhook)->actionDetails();

    expect($details)->toBeArray()
        ->and($details['name'])->toBe('Send payload to Webhooks')
        ->and($details['description'])->toBe("Send HTTP POST payload to the webhook's URL");
});

it('defines form fields', function(): void {
    $fields = (new SendWebhook)->defineFormFields();

    expect($fields)->toBeArray()
        ->and($fields['fields'])->toBeArray()
        ->toHaveKey('webhooks')
        ->toHaveKey('url')
        ->toHaveKey('signature');
});

it('throws an exception when no webhook URL is provided', function(): void {
    $model = Mockery::mock(RuleAction::class);
    $model->shouldReceive('extendableGet')
        ->with('url')
        ->andReturn(null);

    expect(fn() => (new SendWebhook($model))->triggerAction([]))
        ->toThrow(AutomationException::class, 'Send Webhook event rule is missing a valid webhook url');
});

it('dispatches a webhook with the correct payload', function(): void {
    Queue::fake();

    // Mock the model
    $rule = Mockery::mock(AutomationRule::class);
    $rule->shouldReceive('getKey')->andReturn(1);
    $rule->shouldReceive('extendableGet')->with('name')->andReturn('Test Rule');
    $rule->shouldReceive('extendableGet')->with('code')->andReturn('test_rule');

    $model = Mockery::mock(RuleAction::class);
    $model->shouldReceive('extendableGet')
        ->with('url')
        ->andReturn('https://example.com/webhook');
    $model->shouldReceive('extendableGet')
        ->with('signature')
        ->andReturn('secret');
    $model->shouldReceive('extendableGet')
        ->with('automation_rule')
        ->andReturn($rule);

    (new SendWebhook($model))->triggerAction(['test' => 'data']);

    Queue::assertPushed(CallWebhookJob::class, fn(CallWebhookJob $job): bool => $job->payload['action'] === 'test_rule'
        && $job->payload['test'] === 'data'
        && $job->webhookUrl === 'https://example.com/webhook'
        && array_has($job->headers, ['Signature']));
});

it('dispatches a webhook with the correct payload and no signature', function(): void {
    Queue::fake();

    // Mock the model
    $rule = Mockery::mock(AutomationRule::class);
    $rule->shouldReceive('getKey')->andReturn(1);
    $rule->shouldReceive('extendableGet')->with('name')->andReturn('Test Rule');
    $rule->shouldReceive('extendableGet')->with('code')->andReturn('test_rule');
    $model = Mockery::mock(RuleAction::class);
    $model->shouldReceive('extendableGet')
        ->with('url')
        ->andReturn('https://example.com/webhook');
    $model->shouldReceive('extendableGet')
        ->with('signature')
        ->andReturn(null);
    $model->shouldReceive('extendableGet')
        ->with('automation_rule')
        ->andReturn($rule);

    (new SendWebhook($model))->triggerAction(['test' => 'data']);

    Queue::assertPushed(CallWebhookJob::class, fn(CallWebhookJob $job): bool => $job->payload['action'] === 'test_rule'
        && $job->payload['test'] === 'data'
        && $job->webhookUrl === 'https://example.com/webhook'
        && !array_has($job->headers, ['Signature']));
});

it('dispatches a signed webhook from a saved automation rule action', function(): void {
    Queue::fake();

    $rule = AutomationRule::create([
        'code' => 'webhook_rule',
        'name' => 'Webhook Rule',
        'event_class' => 'SomeEvent',
        'is_custom' => 1,
        'status' => 1,
    ]);
    $action = $rule->actions()->create([
        'class_name' => SendWebhook::class,
        'options' => ['url' => 'https://example.com/webhook', 'signature' => 'rule-secret'],
    ]);

    (new SendWebhook($action->fresh()))->triggerAction(['test' => 'data']);

    Queue::assertPushed(CallWebhookJob::class, fn(CallWebhookJob $job): bool => $job->payload['action'] === 'webhook_rule'
        && $job->webhookUrl === 'https://example.com/webhook'
        && $job->meta['webhook_id'] === $rule->getKey()
        && $job->meta['webhook_type'] === AutomationRule::class
        && $job->headers['Signature'] === hash_hmac('sha256', json_encode($job->payload), 'rule-secret'));
});

it('queues a webhook whose event parameters hold objects that cannot be serialized', function(): void {
    Queue::fake();

    $rule = AutomationRule::create([
        'code' => 'webhook_rule',
        'name' => 'Webhook Rule',
        'event_class' => 'SomeEvent',
        'is_custom' => 1,
        'status' => 1,
    ]);
    $action = $rule->actions()->create([
        'class_name' => SendWebhook::class,
        'options' => ['url' => 'https://example.com/webhook', 'signature' => 'rule-secret'],
    ]);
    $status = new class
    {
        public string $name = 'Preparation';

        /**
         * @var \Closure(): true
         */
        public $callback;

        public function __construct()
        {
            $this->callback = fn(): bool => true;
        }
    };

    $action = $action->fresh();
    $action->applyCustomData();

    (new SendWebhook($action))->triggerAction(['order_id' => 5, 'status' => $status]);

    Queue::assertPushed(CallWebhookJob::class, fn(CallWebhookJob $job): bool => $job->payload['order_id'] === 5
        && $job->payload['status']['name'] === 'Preparation'
        && is_string(serialize($job)));
});
