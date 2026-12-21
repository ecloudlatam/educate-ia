<?php

use Illuminate\Database\Capsule\Manager;
use Illuminate\Http\Client\Factory;
use Ingestion\Api;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;

require __DIR__.'/vendor/autoload.php';

$request = Request::createFromGlobals();
if ($request->getPathInfo() === '/health') {
    (new JsonResponse(['status' => 'ok']))->send();
    return;
}
$token = getenv('INGESTION_TOKEN');
if (!$token || !hash_equals('Bearer '.$token, (string) $request->headers->get('Authorization'))) {
    (new JsonResponse(['error' => 'Unauthorized'], 401))->send();
    return;
}
if (!$request->isMethod('POST')) {
    (new JsonResponse(['error' => 'POST required'], 405))->send();
    return;
}
try {
    $db = new Manager();
    $db->addConnection([
        'driver' => 'pgsql',
        'host' => getenv('DB_HOST'),
        'port' => getenv('DB_PORT'),
        'database' => getenv('DB_DATABASE'),
        'username' => getenv('DB_USERNAME'),
        'password' => getenv('DB_PASSWORD'),
        'search_path' => 'public,extensions',
        'sslmode' => getenv('DB_SSLMODE') ?: 'prefer',
    ]);
    $api = new Api(
        $db->getConnection(),
        new Factory(),
        (string) getenv('LLAMA_CLOUD_API_KEY'),
        getenv('DOCUMENT_STORAGE') ?: '/app/storage/app/private',
        null,
        (string) getenv('MINERU_API_KEY'),
        getenv('MINERU_BASE_URL') ?: 'https://mineru.net/api/v4',
        (string) getenv('MINERU_SERVICE_URL'),
        (string) (getenv('MINERU_SERVICE_TOKEN') ?: getenv('INTERNAL_API_TOKEN')),
    );
    $file = $request->files->get('file');
    $data = $file ? json_decode($request->request->get('options'), true, 512, JSON_THROW_ON_ERROR) : $request->toArray();
    $response = new JsonResponse($api->handle(trim($request->getPathInfo(), '/'), $data, $file));
} catch (Throwable $e) {
    error_log($e::class.' in '.basename($e->getFile()).':'.$e->getLine());
    $response = new JsonResponse(['error' => 'Document processing failed'], $e instanceof InvalidArgumentException ? 422 : 500);
}
$response->send();
