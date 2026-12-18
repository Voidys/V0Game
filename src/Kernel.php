<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App;

use App\DependencyInjection\Compiler\AvailableLocalesPass;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use App\Security\TrustedHosts;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

/** Application kernel (MicroKernelTrait: config/ and attribute routes); registers the locale list pass. */
class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /** Applies TRUSTED_HOSTS (see "Security checklist" in README.md): requests with another Host header are answered with 400. */
    public function boot(): void
    {
        parent::boot();

        $patterns = TrustedHosts::patterns((string) ($_SERVER['TRUSTED_HOSTS'] ?? $_ENV['TRUSTED_HOSTS'] ?? ''));
        if ($patterns !== []) {
            Request::setTrustedHosts($patterns);
        }
    }

    /** Loads (or builds) the container; first drops a cache compiled by another release build (production only). */
    protected function initializeContainer(): void
    {
        if (!$this->debug) {
            $this->dropCacheOfOtherBuild();
        }
        parent::initializeContainer();
    }

    /**
     * A release ZIP replaces the code but keeps var/: without debug Symfony never checks whether its compiled container
     * still fits the code, and one built by the previous release (other Symfony classes) breaks every request. The
     * build fingerprint (install/VERSION and Composer's installed packages, a few stat calls) is stored next to the cache;
     * when it changes, the cache of this environment is moved away and removed before the container is loaded, and
     * var/game/.release-changed asks the game to clear its own caches once (GameBootstrap, Maintenance::clearCache()).
     */
    private function dropCacheOfOtherBuild(): void
    {
        $root = $this->getProjectDir();
        $fingerprint = [];
        foreach (['/install/VERSION', '/vendor/composer/installed.php'] as $file) {
            $stat = @stat($root . $file);
            $fingerprint[] = $stat === false ? '-' : $stat['size'] . ':' . $stat['mtime'];
        }
        $fingerprint = implode('|', $fingerprint);
        $cacheDir = $this->getCacheDir();
        $stampFile = $cacheDir . '.build';
        $stamp = @file_get_contents($stampFile);
        if ($stamp === $fingerprint) {
            return;
        }

        $filesystem = new Filesystem();
        // no stamp yet (first start after an update from a release without it) counts as a change when a cache exists
        if (is_dir($cacheDir)) {
            $stale = $cacheDir . '.stale-' . bin2hex(random_bytes(4));
            // a parallel request may have moved it already
            if (@rename($cacheDir, $stale)) {
                $filesystem->remove($stale);
            }
            $filesystem->dumpFile($root . '/var/game/.release-changed', $fingerprint);
        }
        $filesystem->dumpFile($stampFile, $fingerprint);
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new AvailableLocalesPass());
    }

    /**
     * @return list<string> An array of allowed values for APP_ENV
     */
    private function getAllowedEnvs(): array
    {
        return ['prod', 'dev', 'test'];
    }
}
