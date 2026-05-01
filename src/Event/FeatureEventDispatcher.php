<?php
declare(strict_types=1);

namespace FeatureManager\Event;

/**
 * FeatureEventDispatcher
 *
 * Lightweight synchronous event dispatcher for feature flag state changes.
 *
 * Listeners can be any callable or a FeatureEventListenerInterface instance.
 * Register with the wildcard type '*' to receive every event regardless of type.
 * Specific-type listeners always fire before wildcard listeners.
 *
 * Usage:
 *   $dispatcher = new FeatureEventDispatcher();
 *
 *   // Callable listener for activations only
 *   $dispatcher->listen(FeatureEvent::ACTIVATED, function(FeatureEvent $e) {
 *       error_log("Flag {$e->name} activated for {$e->scope}");
 *   });
 *
 *   // Object listener implementing FeatureEventListenerInterface
 *   $dispatcher->listen(FeatureEvent::DEACTIVATED, new AuditListener());
 *
 *   // Wildcard — fires for every event type
 *   $dispatcher->listen('*', new MetricsCollector());
 *
 *   // Wire to Feature once at bootstrap
 *   Feature::useDispatcher($dispatcher);
 */
class FeatureEventDispatcher
{
    /** @var array<string,array<int,callable|FeatureEventListenerInterface>> */
    private $listeners = array();

    /**
     * Register a listener for a specific event type.
     *
     * @param string                                 $type     FeatureEvent constant or '*' for all events
     * @param callable|FeatureEventListenerInterface $listener
     *
     * @return void
     */
    public function listen(string $type, $listener): void
    {
        $this->listeners[$type][] = $listener;
    }

    /**
     * Dispatch an event to all matching listeners.
     *
     * Specific-type listeners fire before wildcard listeners.
     *
     * @param FeatureEvent $event
     *
     * @return void
     */
    public function dispatch(FeatureEvent $event): void
    {
        foreach ($this->listenersFor($event->type) as $listener) {
            $this->call($listener, $event);
        }
    }

    /**
     * Return all listeners registered for the given type plus wildcard listeners.
     *
     * @param string $type
     *
     * @return array<int,callable|FeatureEventListenerInterface>
     */
    private function listenersFor(string $type): array
    {
        return array_merge(
            $this->listeners[$type] ?? array(),
            $this->listeners['*']   ?? array()
        );
    }

    /**
     * Invoke a listener — supports both callable and interface styles.
     *
     * @param callable|FeatureEventListenerInterface $listener
     * @param FeatureEvent                           $event
     *
     * @return void
     */
    private function call($listener, FeatureEvent $event): void
    {
        if ($listener instanceof FeatureEventListenerInterface) {
            $listener->handle($event);
        } else {
            $listener($event);
        }
    }
}
