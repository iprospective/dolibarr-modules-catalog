<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * APP_CACHE_DIR: a separate cache for a long collection, so that clearing the cache of the
     * application (a code change while it runs) does not pull the files from under its feet.
     */
    public function getCacheDir(): string
    {
        $dir = $_SERVER['APP_CACHE_DIR'] ?? $_ENV['APP_CACHE_DIR'] ?? null;

        return \is_string($dir) && '' !== $dir ? rtrim($dir, '/').'/'.$this->environment : parent::getCacheDir();
    }

    /**
     * @return list<string> An array of allowed values for APP_ENV
     */
    private function getAllowedEnvs(): array
    {
        return ['prod', 'dev', 'test'];
    }
}
