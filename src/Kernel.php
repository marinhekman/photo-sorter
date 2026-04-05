<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * When running as a phar, the kernel project dir points inside the phar
     * archive which is read-only. We override cache/log dirs to use a writable
     * temp location instead.
     */
    public function getCacheDir(): string
    {
        return $this->getVarDir() . '/cache/' . $this->environment;
    }

    public function getLogDir(): string
    {
        return $this->getVarDir() . '/log';
    }

    private function getVarDir(): string
    {
        // Set by the phar stub, or fall back to the standard var/ location
        $varDir = \getenv('APP_VAR_DIR');
        if ($varDir) return $varDir;

        // Running from source — use project var/ as normal
        return $this->getProjectDir() . '/var';
    }
}
