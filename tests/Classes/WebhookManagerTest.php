<?php

declare(strict_types=1);

namespace IgniterLabs\Webhook\Tests\Classes;

use Igniter\System\Classes\ExtensionManager;
use IgniterLabs\Webhook\Classes\WebhookManager;
use IgniterLabs\Webhook\Jobs\SafeCallWebhookJob as CallWebhookJob;
use IgniterLabs\Webhook\Models\Outgoing;
use IgniterLabs\Webhook\Models\Settings;
use IgniterLabs\Webhook\WebhookEvents\Category;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;

beforeEach(function(): void {
    $this->manager = new WebhookManager;
});

it('does not boot when already booted', function(): void {
    $this->manager->boot();

    // Call boot again to check if it does not change the booted state
    $this->manager->boot();

    expect($this->manager->isBooted())->toBeTrue();
});

it('does not boot when not configured', function(): void {
    Schema::shouldReceive('hasTable')
        ->with('igniterlabs_webhook_outgoing')
        ->andReturnFalse();

    $this->manager->boot();

    expect($this->manager->isBooted())->toBeFalse();
});

it('applies webhook config values', function(): void {
    Settings::set([
        'verify_ssl' => true,
        'timeout_in_seconds' => 30,
        'tries' => 5,
        'server_signature_header' => 'X-Webhook-Signature',
        'headers' => [
            ['key' => 'Test-Header', 'value' => 'value'],
        ],
    ]);

    $this->manager->applyWebhookConfigValues();

    expect(config('webhook-server'))
        ->toHaveKey('verify_ssl', true)
        ->toHaveKey('timeout_in_seconds', 30)
        ->toHaveKey('tries', 5)
        ->toHaveKey('signature_header_name', 'X-Webhook-Signature')
        ->toHaveKey('headers', [
            'Content-Type' => 'application/json',
            'Test-Header' => 'value',
        ]);
});

it('applies a disabled verify ssl setting', function(): void {
    config(['webhook-server.verify_ssl' => true]);
    Settings::set(['verify_ssl' => 0]);

    $this->manager->applyWebhookConfigValues();

    expect(config('webhook-server.verify_ssl'))->toBeFalse();
});

it('keeps the default verify ssl config when the setting is unset', function(): void {
    config(['webhook-server.verify_ssl' => true]);
    Settings::clearInternalCache();

    $this->manager->applyWebhookConfigValues();

    expect(config('webhook-server.verify_ssl'))->toBeTrue();
});

it('lists event objects', function(): void {
    // Mock the listEvents method
    $mockManager = Mockery::mock($this->manager)->makePartial();
    $mockManager->shouldReceive('listEvents')
        ->andReturn(['category' => Category::class]);

    $eventObjects = $mockManager->listEventObjects();

    expect($eventObjects)->toHaveKey('category')
        ->and($eventObjects['category'])->toBeInstanceOf(Category::class);
});

it('lists events', function(): void {
    $extensionManager = Mockery::mock(ExtensionManager::class);
    $extensionManager->shouldReceive('getRegistrationMethodValues')
        ->with('registerWebhookEvents')
        ->andReturn([
            ['category' => Category::class],
        ]);

    app()->instance(ExtensionManager::class, $extensionManager);

    $events = $this->manager->listEvents();

    expect($events)->toHaveKey('category')
        ->and($events['category'])->toBe(Category::class);
});

it('registers a webhook event', function(): void {
    $this->manager->registerWebhookEvent(['test' => 'TestClass']);

    $events = $this->manager->listEvents();

    expect($events)->toHaveKey('test')
        ->and($events['test'])->toBe('TestClass');
});

it('registers a callback', function(): void {
    $called = false;

    $this->manager->registerCallback(function($manager) use (&$called): void {
        $called = true;
        $manager->registerWebhookEvent(['callback' => 'CallbackClass']);
    });

    $events = $this->manager->listEvents();

    expect($called)->toBeTrue();
    expect($events)->toHaveKey('callback');
    expect($events['callback'])->toBe('CallbackClass');
});

it('lets listeners skip a webhook for an event', function(): void {
    Queue::fake();
    $kept = Outgoing::factory()->create(['url' => 'https://kept.test', 'events' => ['category'], 'is_active' => true]);
    $skipped = Outgoing::factory()->create(['url' => 'https://skipped.test', 'events' => ['category'], 'is_active' => true]);
    $seen = [];

    Event::listen('igniterlabs.webhook.shouldDispatch', function(Outgoing $webhook, string $eventCode, string $actionCode, array $args) use ($skipped, &$seen): ?bool {
        $seen[] = [$eventCode, $actionCode, $args];

        return $webhook->is($skipped) ? false : null;
    });

    $this->manager->runWebhookEvent('category', 'created', ['category' => ['name' => 'Pizza']], ['original-arg']);

    Queue::assertPushed(CallWebhookJob::class, 1);
    Queue::assertPushed(CallWebhookJob::class, fn(CallWebhookJob $job): bool => $job->webhookUrl === $kept->url);
    expect($seen[0])->toBe(['category', 'created', ['original-arg']]);
});

it('sends webhooks with settings changed after the worker booted', function(): void {
    Queue::fake();
    // The long-running worker booted the manager before the admin changed the settings.
    resolve(WebhookManager::class)->boot();
    Outgoing::factory()->create([
        'url' => 'https://live.test',
        'events' => ['category'],
        'is_active' => true,
        'config_data' => ['secret_key' => 'test-secret'],
    ]);

    Settings::set([
        'timeout_in_seconds' => 45,
        'tries' => 7,
        'server_signature_header' => 'X-Live-Signature',
        'headers' => [['key' => 'X-Live', 'value' => 'yes']],
    ]);

    resolve(WebhookManager::class)->runWebhookEvent('category', 'created', ['category' => ['name' => 'Pizza']]);

    Queue::assertPushed(CallWebhookJob::class, fn(CallWebhookJob $job): bool => $job->requestTimeout === 45
        && $job->tries === 7
        && ($job->headers['X-Live'] ?? null) === 'yes'
        && array_key_exists('X-Live-Signature', $job->headers));
});

it('drops a header that was removed from the settings', function(): void {
    Settings::set(['headers' => [['key' => 'X-Old', 'value' => 'old']]]);
    $this->manager->applyWebhookConfigValues();

    Settings::set(['headers' => [['key' => 'X-New', 'value' => 'new']]]);
    $this->manager->applyWebhookConfigValues();

    expect(config('webhook-server.headers'))
        ->toHaveKey('X-New', 'new')
        ->not->toHaveKey('X-Old');
});
