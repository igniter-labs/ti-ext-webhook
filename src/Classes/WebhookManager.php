<?php

declare(strict_types=1);

namespace IgniterLabs\Webhook\Classes;

use Igniter\Flame\Support\Facades\Igniter;
use Igniter\System\Classes\ExtensionManager;
use IgniterLabs\Webhook\Models\Outgoing;
use IgniterLabs\Webhook\Models\Settings;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Spatie\WebhookServer\WebhookCall;

class WebhookManager
{
    protected array $webhookEvents = [];

    /**
     * @var array A cache of webhook events.
     */
    protected array $webhookEventsCache = [];

    /**
     * @var array Cache of registration callbacks.
     */
    protected array $webhookEventsCallbacks = [];

    protected bool $booted = false;

    /**
     * @var array|null The package's webhook-server config, before any settings were applied.
     */
    protected ?array $defaultConfig = null;

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        if (!$this->isConfigured()) {
            return;
        }

        $this->bindWebhookEvents();

        $this->booted = true;
    }

    /**
     * A webhook call set up with the current webhook settings.
     */
    public function newWebhookCall(): WebhookCall
    {
        $this->applyWebhookConfigValues();

        return WebhookCall::create();
    }

    /**
     * Applies the current webhook settings over the package's webhook-server config. Called each
     * time a webhook is created or sent, not once at boot: in long-running workers such as Octane
     * or queue workers, boot happens once, and settings changed later must still take effect.
     * Each call starts from the package defaults, so repeated calls do not pile up headers or keep
     * a setting that was since cleared.
     */
    public function applyWebhookConfigValues(): void
    {
        $defaults = $this->defaultConfig ??= (array)Config::get('webhook-server', []);

        $verifySsl = Settings::get('verify_ssl');
        Config::set('webhook-server.verify_ssl', is_null($verifySsl) || $verifySsl === '' ? array_get($defaults, 'verify_ssl') : (bool)$verifySsl);
        Config::set('webhook-server.timeout_in_seconds', Settings::get('timeout_in_seconds') ?: array_get($defaults, 'timeout_in_seconds'));
        Config::set('webhook-server.tries', Settings::get('tries') ?: array_get($defaults, 'tries'));
        Config::set('webhook-server.signature_header_name', Settings::get('server_signature_header') ?: array_get($defaults, 'signature_header_name'));
        Config::set('webhook-server.headers', array_merge((array)array_get($defaults, 'headers', []), Settings::getHeaders()));
    }

    public function isConfigured(): bool
    {
        return Igniter::hasDatabase()
            && Schema::hasTable('igniterlabs_webhook_outgoing');
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }

    public function bindWebhookEvents(): void
    {
        collect($this->listEvents())->each(function($eventClass, $eventCode): void {
            if (method_exists($eventClass, 'registerEventListeners')) {
                $eventListeners = $eventClass::registerEventListeners();
                foreach ($eventListeners as $actionCode => $systemEvent) {
                    $this->bindWebhookEvent($systemEvent, $eventCode, $actionCode, $eventClass);
                }
            }
        });
    }

    public function bindWebhookEvent($systemEvent, $eventCode, $actionCode, $eventClass): void
    {
        Event::listen($systemEvent, function() use ($eventCode, $actionCode, $eventClass): void {
            if (method_exists($eventClass, 'makePayloadFromEvent')) {
                $args = func_get_args();
                $payload = $eventClass::makePayloadFromEvent($args, $actionCode);
                if (array_filter($payload ?? [])) {
                    $this->runWebhookEvent($eventCode, $actionCode, $payload, $args);
                }
            }
        });
    }

    public function runWebhookEvent($eventCode, $actionCode, array $payload, array $eventArgs = []): void
    {
        throw_unless(class_exists($eventClass = $this->getEventClass($eventCode)),
            new InvalidArgumentException('Webhook event class ['.$eventClass.'] not found'),
        );

        Outgoing::listWebhooksForEvent($eventCode)
            ->each(function(Outgoing $model) use ($eventClass, $eventCode, $actionCode, $payload, $eventArgs): void {
                if (Event::dispatch('igniterlabs.webhook.shouldDispatch', [$model, $eventCode, $actionCode, $eventArgs], true) === false) {
                    return;
                }

                if ($model->applyEventClass($eventClass)) {
                    $model->setEventPayload($payload);
                    $model->dispatchWebhook($actionCode, $eventCode);
                }
            });
    }

    //
    // Registration
    //

    /**
     * Returns a single event class name
     *
     * @return string
     */
    public function getEventClass($eventCode)
    {
        return array_get($this->listEvents(), $eventCode);
    }

    /**
     * Returns a single event object
     *
     * @return BaseEvent
     */
    public function getEventObject($eventCode)
    {
        return array_get($this->listEventObjects(), $eventCode);
    }

    /**
     * Returns a list of registered webhooks events.
     * @return array Array keys are class names.
     */
    public function listEventObjects()
    {
        $results = [];
        foreach ($this->listEvents() as $code => $className) {
            if (class_exists($className)) {
                $results[$code] = new $className;
            }
        }

        return $results;
    }

    /**
     * Returns a list of registered webhooks events.
     * @return array Array keys are class names.
     */
    public function listEvents()
    {
        if ($this->webhookEventsCache) {
            return $this->webhookEventsCache;
        }

        foreach ($this->webhookEventsCallbacks as $callback) {
            $callback($this);
        }

        $webhookEventsBundles = resolve(ExtensionManager::class)->getRegistrationMethodValues('registerWebhookEvents');
        foreach ($webhookEventsBundles as $definitions) {
            if (is_array($definitions)) {
                $this->registerWebhookEvent($definitions);
            }
        }

        return $this->webhookEventsCache = $this->webhookEvents;
    }

    public function registerWebhookEvent($definitions): void
    {
        if (!$this->webhookEvents) {
            $this->webhookEvents = [];
        }

        foreach ($definitions as $eventCode => $eventClass) {
            $this->webhookEvents[$eventCode] = $eventClass;
        }
    }

    /**
     * Manually registers webhooks events for consideration.
     * Usage:
     * <pre>
     *   ProviderManager::registerCallback(function($manager){
     *       $manager->registerProviders([
     *
     *       ]);
     *   });
     * </pre>
     */
    public function registerCallback(callable $definitions): void
    {
        $this->webhookEventsCallbacks[] = $definitions;
    }
}
