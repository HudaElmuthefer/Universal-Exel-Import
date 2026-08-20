<?php

namespace App\Services\Mapping;

class PythonMappingClient
{
    private string $baseUrl;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) env('PYTHON_WORKER_URL', 'http://127.0.0.1:8765'), '/');
    }

    /**
     * @param string[] $sourceColumns
     * @param array<int, array{name:string,type:string,nullable:bool}> $targetFields
     * @return array<int, array{excel_column:string,target_field:?string,confidence:float,reason:string,transformation:?string}>|null
     */
    public function suggest(array $sourceColumns, array $targetFields): ?array
    {
        $payload = json_encode([
            'source_columns' => array_values($sourceColumns),
            'target_fields' => array_values($targetFields),
        ], JSON_UNESCAPED_UNICODE);

        if ($payload === false) {
            return null;
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
                'content' => $payload,
                'timeout' => 1.2,
                'ignore_errors' => true,
            ],
        ]);

        try {
            $raw = @file_get_contents($this->baseUrl.'/match-columns', false, $context);
            if ($raw === false) {
                return null;
            }
            $decoded = json_decode($raw, true);
            if (! is_array($decoded) || ! ($decoded['ok'] ?? false) || ! is_array($decoded['suggestions'] ?? null)) {
                return null;
            }
            return $decoded['suggestions'];
        } catch (\Throwable) {
            return null;
        }
    }
}
