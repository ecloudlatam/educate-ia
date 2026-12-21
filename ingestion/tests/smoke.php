<?php

use Illuminate\Database\Capsule\Manager;
use Illuminate\Http\Client\Factory;
use Ingestion\Api;
use Symfony\Component\HttpFoundation\File\UploadedFile;

require dirname(__DIR__).'/vendor/autoload.php';

$db = new Manager();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$conn = $db->getConnection();
$conn->unprepared('
    CREATE TABLE book_page_analyses (id INTEGER PRIMARY KEY, material_id INTEGER, revision TEXT,
        page_number INTEGER, markdown TEXT, analysis TEXT, model TEXT, active INTEGER DEFAULT 0,
        UNIQUE(material_id,revision,page_number));
    CREATE TABLE materials (id INTEGER PRIMARY KEY, parse_job TEXT, parse_options TEXT, page_count INTEGER, updated_at TEXT);
    INSERT INTO materials (id, parse_job) VALUES (1, "job-mineru-1");
    CREATE TABLE book_images (id INTEGER PRIMARY KEY, material_id INTEGER, section_id INTEGER, page_number INTEGER,
        filename TEXT, storage_path TEXT, mime_type TEXT, size_bytes INTEGER, caption TEXT, created_at TEXT);
    CREATE TABLE book_sections (id INTEGER PRIMARY KEY, material_id INTEGER, parent_id INTEGER,
        position INTEGER, level INTEGER, title TEXT, page_start INTEGER, page_end INTEGER,
        char_count INTEGER, token_estimate INTEGER);
    CREATE TABLE book_chunks (id INTEGER PRIMARY KEY, material_id INTEGER, section_id INTEGER,
        page_number INTEGER, position INTEGER, heading_path TEXT, content TEXT, token_estimate INTEGER);
');

$http = new Factory();
$http->preventStrayRequests();
function decision(array $segments): array
{
    $data = array_map(fn ($s) => ['start' => $s[0], 'action' => $s[1], 'title' => $s[2],
        'kind' => 'texto', 'topic' => 'matemáticas'], $segments);
    return ['candidates' => [['content' => ['parts' => [['text' => json_encode($data)]]]]]];
}

$fakePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
$http->fake([
    'generativelanguage.googleapis.com/*' => $http->sequence()
        ->push(decision([[1, 'skip', '']]))
        ->push(decision([[1, 'chapter', 'Álgebra'], [3, 'section', 'Ecuaciones']]))
        ->push(decision([[1, 'continue', '']]))
        ->push(decision([[8, 'chapter', 'Inválido']])),
    'mineru.local:8000/parse' => $http->response(['job_id' => 'job-mineru-1', 'short_id' => 'doc1', 'tier' => 'standard', 'status' => 'pending']),
    'mineru.local:8000/parse/job-mineru-1' => $http->sequence()
        ->push(['job_id' => 'job-mineru-1', 'status' => 'running', 'pages' => [], 'images' => []])
        ->push([
            'job_id' => 'job-mineru-1',
            'status' => 'done',
            'page_count' => 3,
            'pages' => [
                ['page' => 1, 'markdown' => 'Contenido: Álgebra, página 2. Geometría, página 20.'],
                ['page' => 2, 'markdown' => "Álgebra\n![Figura](images/p2-b1.png)\nUna ecuación es una igualdad.", 'footer' => '1'],
                ['page' => 3, 'markdown' => 'Resuelve x + 2 = 4.'],
            ],
            'images' => [
                ['filename' => 'p2-b1.png', 'page_number' => 2, 'caption' => 'Figura', 'mime_type' => 'image/png', 'asset_path' => '/assets/job-mineru-1/p2-b1.png'],
            ],
        ]),
    'mineru.local:8000/assets/job-mineru-1/p2-b1.png' => $http->response($fakePng, 200, ['Content-Type' => 'image/png']),
]);

$storage = sys_get_temp_dir().'/mineru_smoke_'.bin2hex(random_bytes(4));
$api = new Api($conn, $http, 'http://mineru.local:8000', 'internal-secret', $storage, new Ingestion\PageInterpreter($http, 'test', 'test'));

$tmp = tmpfile();
fwrite($tmp, "%PDF-1.4\n%%EOF");
$file = new UploadedFile(stream_get_meta_data($tmp)['uri'], 'example.pdf', null, null, true);

$upload = $api->handle('upload', ['tier' => 'standard', 'extract_images' => true], $file);
$task = ['materialId' => 1, 'job' => $upload['result']['parse_job']];
if ($api->handle('result', $task)['result'] !== null) {
    throw new RuntimeException('Tarea pendiente no reconocida');
}
$done = $api->handle('result', $task);
$savedImg = $conn->table('book_images')->where('material_id', 1)->first();
if ($done['result']['page_count'] !== 3 || $done['result']['images_count'] !== 1
    || ! $savedImg || $savedImg->filename !== 'p2-b1.png'
    || $conn->table('book_chunks')->count() < 1 || $conn->table('book_sections')->count() < 1) {
    throw new RuntimeException('Índice o figuras incompletas');
}

$api->handle('reindex', ['materialId' => 1]);
$sections = $conn->table('book_sections')->orderBy('position')->get();
$chunks = $conn->table('book_chunks')->orderBy('position')->get();
if (count($sections) !== 2 || $sections[1]->parent_id !== $sections[0]->id || count($chunks) !== 3
    || $chunks[0]->page_number !== 2 || $chunks[2]->section_id !== $sections[1]->id
    || $conn->table('book_page_analyses')->count() !== 3) {
    throw new RuntimeException('Jerarquía o caché incorrecta');
}

try {
    $api->handle('text', ['materialId' => 1, 'text' => 'Página de prueba']);
    throw new RuntimeException('Se aceptó un rango inválido');
} catch (RuntimeException $e) {
    if (! str_contains($e->getMessage(), 'cobertura') || $conn->table('book_chunks')->count() !== 3) {
        throw $e;
    }
}

$txt = tmpfile();
$original = "1. ¿Qué es una ecuación?\nRespuesta: una igualdad.";
fwrite($txt, $original);
$plain = new UploadedFile(stream_get_meta_data($txt)['uri'], 'ejemplo.txt', null, null, true);
$source = $api->handle('upload', [], $plain)['result'];
if ($source['document'] !== $original || $source['body'] !== '' || isset($source['expected'])
    || isset($done['result']['expected']) || isset($done['result']['body'])) {
    throw new RuntimeException('Se convirtió un documento en cuestionario');
}
echo "OK\n";
