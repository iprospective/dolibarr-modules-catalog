<?php

namespace App\EventSubscriber;

use App\Account\AppSettings;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Loads the settings of the tool once per request or command, for the code that reads them without
 * a service (scores, thresholds, page size: AppSettings::value()). No database yet: the defaults.
 */
final class SettingsLoader implements EventSubscriberInterface
{
    public function __construct(private readonly AppSettings $settings)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['load', 100], ConsoleEvents::COMMAND => ['load', 100]];
    }

    public function load(): void
    {
        try {
            $this->settings->load();
        } catch (\Throwable) {
            AppSettings::unload();
        }
    }
}
