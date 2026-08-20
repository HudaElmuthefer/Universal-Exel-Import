<?php

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$key = config('services.gemini.api_key');
$model = config('services.gemini.model');
echo 'configured=' . (! empty($key) ? 'yes' : 'no') . PHP_EOL;
echo 'model=' . $model . PHP_EOL;
echo 'key_prefix=' . substr((string) $key, 0, 6) . '...' . PHP_EOL;

$models = ['gemini-3.6-flash'];
foreach ($models as $testModel) {
    $url = "https://generativelanguage.googleapis.com/v1beta/models/{$testModel}:generateContent?key={$key}";
    $body = json_encode([
        'contents' => [['parts' => [['text' => 'Reply JSON: {"ok":true}']]]],
        'generationConfig' => ['responseMimeType' => 'application/json'],
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    $result = curl_exec($ch);
    $error = curl_error($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    echo "{$testModel}: status={$status}";
    if ($error !== '') {
        echo " error={$error}";
    } elseif ($status >= 200 && $status < 300) {
        echo ' ok';
    } else {
        $decoded = json_decode((string) $result, true);
        $msg = $decoded['error']['message'] ?? substr((string) $result, 0, 120);
        echo ' msg=' . $msg;
    }
    echo PHP_EOL;
}
