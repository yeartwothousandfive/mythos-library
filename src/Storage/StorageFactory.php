<?php

declare(strict_types=1);

namespace Mythos\Storage;

use Mythos\Config\Config;

final class StorageFactory
{
    public static function create(Config $config): StorageInterface
    {
        if ($config->isR2Configured()) {
            return new R2Storage(
                $config->r2Endpoint(),
                $config->r2Bucket(),
                $config->r2AccessKeyId(),
                $config->r2SecretAccessKey()
            );
        }

        // In local development without R2 credentials yet, use safe local dev storage fallback
        if (!$config->isProduction()) {
            return new LocalStorage(
                $config->rootDir() . '/storage/local',
                $config->appKey()
            );
        }

        // In production, never fall back to ephemeral container disk
        return new R2Storage('', '', '', '');
    }
}
