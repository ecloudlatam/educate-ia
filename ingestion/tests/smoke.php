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
    CREATE TABLE materials (id INTEGER PRIMARY KEY, parse_job TEXT, page_count INTEGER, updated_at TEXT);
    INSERT INTO materials (id, parse_job) VALUES (1, "sample-job");
    CREATE TABLE book_images (id INTEGER PRIMARY KEY, material_id INTEGER, page_number INTEGER);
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
$http->fake([
    'generativelanguage.googleapis.com/*' => $http->sequence()
        ->push(decision([[1, 'skip', '']]))
        ->push(decision([[1, 'chapter', 'Álgebra'], [3, 'section', 'Ecuaciones']]))
        ->push(decision([[1, 'continue', '']]))
        ->push(decision([[8, 'chapter', 'Inválido']])),
    '*/v1/beta/files' => $http->response(['id' => 'sample-file']),
    '*/v2/parse' => $http->response(['id' => 'sample-job']),
    '*/v2/parse/sample-job*' => $http->sequence()
        ->push(['job' => ['status' => 'PENDING']])
        ->push(['job' => ['status' => 'COMPLETED'], 'markdown' => ['pages' => [
            ['page_number' => 1, 'markdown' => "Contenido: Álgebra, página 2. Geometría, página 20."],
            ['page_number' => 2, 'markdown' => "Álgebra\nEstudiamos relaciones.\nUna ecuación es una igualdad.", 'footer' => '1'],
            ['page_number' => 3, 'markdown' => "Resuelve x + 2 = 4."],
        ]]]),
]);
$api = new Api($conn, $http, 'test', sys_get_temp_dir(), new Ingestion\PageInterpreter($http, 'test', 'test'));
$tmp = tmpfile();
fwrite($tmp, "%PDF-1.4\n%%EOF");
$file = new UploadedFile(stream_get_meta_data($tmp)['uri'], 'example.pdf', null, null, true);
$upload = $api->handle('upload', ['extract_images' => false], $file);
$task = ['materialId' => 1, 'job' => $upload['result']['parse_job']];
if ($api->handle('result', $task)['result'] !== null) {
    throw new RuntimeException('Tarea pendiente no reconocida');
}
$done = $api->handle('result', $task);
if ($done['result']['page_count'] !== 3 || $conn->table('book_chunks')->count() < 1
    || $conn->table('book_sections')->count() < 1 || $done['usage']['response_payload']['pages_ok'] !== 3) {
    throw new RuntimeException('Índice incompleto');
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
    if (!str_contains($e->getMessage(), 'cobertura') || $conn->table('book_chunks')->count() !== 3) {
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
