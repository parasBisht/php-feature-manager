<?php
declare(strict_types=1);

namespace FeatureManager\Event;

/**
 * FeatureEventListenerInterface
 *
 * Implement this interface to receive feature flag state-change notifications
 * as typed objects rather than raw callables.
 *
 * Alternatively, pass any callable to FeatureEventDispatcher::listen() —
 * this interface is optional. Both styles are supported.
 *
 * Usage:
 *   class AuditListener implements FeatureEventListenerInterface {
 *       public function handle(FeatureEvent $event): void {
 *           // persist to audit log table
 *       }
 *   }
 *   $dispatcher->listen(FeatureEvent::ACTIVATED, new AuditListener());
 */
interface FeatureEventListenerInterface
{
    /**
     * Handle a feature flag state-change event.
     *
     * @param FeatureEvent $event
     *
     * @return void
     */
    public function handle(FeatureEvent $event): void;
}
