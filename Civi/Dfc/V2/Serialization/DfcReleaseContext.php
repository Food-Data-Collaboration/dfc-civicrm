<?php

declare(strict_types=1);

namespace Civi\Dfc\V2\Serialization;

use Civi\Dfc\V2\Identity\DfcReleaseConfig;

/** Runtime release-scoped JSON-LD context; no hard-coded DFC version. */
final class DfcReleaseContext
{
    public static function contextUrl(): string
    {
        $override = NULL;
        if (class_exists(\Civi::class)) {
            try {
                $override = \Civi::settings()->get('dfc_default_namespace');
            } catch (\Throwable $e) {
                $override = NULL;
            }
        }
        $overrides = ['platform_base_uri' => 'http://localhost']; // constructor requirement only; context URL independently derived
        if (is_string($override) && trim($override) !== '') {
            // Historical setting is documented as namespace/base override.
            // Accept an explicitly supplied context URL only; don't reinterpret
            // an arbitrary base URL as a context document.
            if (filter_var(trim($override), FILTER_VALIDATE_URL) && (str_ends_with(trim($override), '.json') || str_contains(trim($override), '/context_'))) {
                return trim($override);
            }
        }

        $releaseFile = dirname(__DIR__, 4) . '/config/dfc-release.yaml';
        $config = DfcReleaseConfig::fromDescriptorFile($releaseFile, $overrides);
        return $config->contextUrl();
    }

    public static function config(): DfcReleaseConfig
    {
        $override = NULL;
        if (class_exists(\Civi::class)) {
            try {
                $override = \Civi::settings()->get('dfc_default_namespace');
            } catch (\Throwable $e) {
                $override = NULL;
            }
        }
        $releaseFile = dirname(__DIR__, 4) . '/config/dfc-release.yaml';
        $platformBase = 'http://localhost';
        if (class_exists(\Civi::class)) {
            try {
                $cmsBase = \CRM_Utils_System::baseURL();
                if (is_string($cmsBase) && filter_var($cmsBase, FILTER_VALIDATE_URL)) {
                    $platformBase = $cmsBase;
                }
            } catch (\Throwable $e) {
                // leave placeholder used only to construct release config; no output uses it
            }
        }
        $overrides = ['platform_base_uri' => $platformBase];
        if (is_string($override) && filter_var(trim($override), FILTER_VALIDATE_URL)) {
            // `dfc_default_namespace` is not a proven `context_url` setting.
            // Don't pretend an arbitrary base URI is a context document.
        }
        return DfcReleaseConfig::fromDescriptorFile($releaseFile, $overrides);
    }
}
