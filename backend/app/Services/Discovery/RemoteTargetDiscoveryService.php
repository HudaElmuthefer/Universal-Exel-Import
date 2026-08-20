<?php

namespace App\Services\Discovery;

use Illuminate\Support\Facades\Http;

/**
 * Safe, read-only discovery for a remote program URL. Only ever performs
 * plain GET requests to the base URL and a small allowlist of well-known,
 * publicly-served API discovery documents (swagger/openapi/graphql
 * introspection endpoints) -- the same kind of request a browser makes
 * just by visiting the site. Never attempts to authenticate, guess
 * credentials, or probe anything behind a login wall.
 */
class RemoteTargetDiscoveryService
{
    private const DISCOVERY_PATHS = [
        '/api' => 'rest_api',
        '/api/health' => 'rest_api',
        '/swagger.json' => 'rest_api',
        '/swagger/v1/swagger.json' => 'rest_api',
        '/openapi.json' => 'rest_api',
        '/graphql' => 'graphql_api',
    ];

    public function analyze(string $url): array
    {
        $base = rtrim($url, '/');

        try {
            $response = Http::timeout(8)->get($base);
        } catch (\Throwable $e) {
            return $this->result('unreachable', 0, [], "تعذّر الوصول للرابط: {$e->getMessage()}", 'discovery.url_unreachable', ['error' => $e->getMessage()]);
        }

        if ($response->failed() && $response->status() >= 500) {
            return $this->result('unreachable', 0, [], "الخادم استجاب بخطأ ({$response->status()}).", 'discovery.server_error_status', ['status' => $response->status()]);
        }

        foreach (self::DISCOVERY_PATHS as $path => $mode) {
            try {
                $probe = Http::timeout(5)->get($base . $path);
                if ($probe->successful()) {
                    return $this->result($mode, 0.7, [
                        'connection_mode' => $mode,
                        'base_url' => $base,
                        'api_url' => $base . $path,
                    ], "تم العثور على نقطة اكتشاف API عامة على {$path}.", 'discovery.api_endpoint_found', ['path' => $path]);
                }
            } catch (\Throwable) {
                // ignore and continue probing the next known discovery path
            }
        }

        return $this->result(
            'unknown',
            0,
            [],
            'الموقع قابل للوصول، لكن لم يتم تكوين واجهة استيراد بيانات مصرَّح بها.',
            'discovery.no_import_interface_configured'
        );
    }

    private function result(string $type, float $confidence, array $prefill, string $explanation, ?string $explanationKey = null, array $explanationParams = []): array
    {
        return [
            'type' => $type,
            'confidence' => $confidence,
            'prefill' => $prefill,
            'explanation' => $explanation,
            'explanation_key' => $explanationKey,
            'explanation_params' => $explanationParams,
        ];
    }
}
