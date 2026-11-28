<?php

namespace App\Twig;

use App\Account\AppSettings;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** setting('name'): a setting of the tool in the templates (administration › Configuration). */
final class SettingsExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('setting', static fn (string $name) => AppSettings::value($name))];
    }
}
