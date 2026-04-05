<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function getCacheDir(): string
    {
        $varDir = $this->getVarDir();

        // When running as a phar, use the pre-warmed cache bundled inside it.
        // The cache is read-only inside the phar which is fine for prod.
        $pharPath = getenv('PHAR_PATH');
        if ($pharPath) {
            return 'phar://' . str_replace('\\', '/', $pharPath) . '/var/cache/' . $this->environment;
        }

        return $varDir . '/cache/' . $this->environment;
    }

    public function getLogDir(): string
    {
        return $this->getVarDir() . '/log';
    }

    private function getVarDir(): string
    {
        $varDir = getenv('APP_VAR_DIR');
        if ($varDir) return $varDir;
        return $this->getProjectDir() . '/var';
    }
}
