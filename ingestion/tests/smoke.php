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
    INSERT INTO materials (id, parse_job) VALUES (1, "sample-job");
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

// End-to-end MinerU v4 smoke test (batch upload -> raw PUT -> ZIP -> content_list + images)
$mineruZipPath = tempnam(sys_get_temp_dir(), 'mineru_smoke_');
$zip = new ZipArchive();
$zip->open($mineruZipPath, ZipArchive::OVERWRITE);
$zip->addFromString('book_content_list.json', json_encode([
    ['type' => 'text', 'text' => 'Escritura creativa', 'text_level' => 2, 'page_idx' => 0],
    ['type' => 'image', 'img_path' => 'images/fig_01.png', 'image_caption' => ['Esquema de leyenda'], 'page_idx' => 0],
    ['type' => 'table', 'table_body' => '<table><tr><td>¿Qué personajes participan?</td><td></td></tr></table>', 'page_idx' => 0],
    ['type' => 'discarded', 'text' => '107', 'page_idx' => 0],
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
$zip->addFromString('images/fig_01.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
$zip->close();
$mineruZipBytes = file_get_contents($mineruZipPath);
@unlink($mineruZipPath);

$mineruHttp = new Factory();
$mineruHttp->preventStrayRequests();
$putHasContentType = null;
$mineruHttp->fake([
    'generativelanguage.googleapis.com/*' => $mineruHttp->sequence()->push(decision([[1, 'chapter', 'Escritura creativa']])),
    'mineru.net/api/v4/file-urls/batch' => $mineruHttp->response([
        'code' => 0,
        'msg' => 'ok',
        'data' => ['batch_id' => 'batch-mineru-1', 'file_urls' => ['https://oss.mineru.test/upload-1']],
    ]),
    'oss.mineru.test/upload-1' => function ($req) use (&$putHasContentType, $mineruHttp) {
        $putHasContentType = $req->hasHeader('Content-Type');
        return $mineruHttp->response('', 200);
    },
    'mineru.net/api/v4/extract-results/batch/batch-mineru-1' => $mineruHttp->sequence()
        ->push(['code' => 0, 'data' => ['extract_result' => [['state' => 'running']]]])
        ->push(['code' => 0, 'data' => ['extract_result' => [['state' => 'done', 'full_zip_url' => 'https://cdn.mineru.test/result.zip']]]]),
    'cdn.mineru.test/result.zip' => $mineruHttp->response($mineruZipBytes, 200, ['Content-Type' => 'application/zip']),
]);
$mineruStorage = sys_get_temp_dir().'/mineru_smoke_storage_'.bin2hex(random_bytes(4));
$mineruApi = new Api($conn, $mineruHttp, '', $mineruStorage, new Ingestion\PageInterpreter($mineruHttp, 'test', 'test'), 'mineru-key');
$mineruUpload = $mineruApi->handle('upload', ['tier' => 'vlm', 'extract_images' => true], $file);
if ($putHasContentType !== false || $mineruUpload['result']['parse_job'] !== 'mineru:batch-mineru-1') {
    throw new RuntimeException('Fallo en subida MinerU');
}
$conn->table('materials')->insert([
    'id' => 2,
    'parse_job' => $mineruUpload['result']['parse_job'],
    'parse_options' => $mineruUpload['result']['parse_options'],
]);
$mineruTask = ['materialId' => 2, 'job' => 'mineru:batch-mineru-1'];
if ($mineruApi->handle('result', $mineruTask)['result'] !== null) {
    throw new RuntimeException('Estado pendiente de MinerU no reconocido');
}
$mineruDone = $mineruApi->handle('result', $mineruTask);
$savedImg = $conn->table('book_images')->where('material_id', 2)->first();
$analysisRow = $conn->table('book_page_analyses')->where('material_id', 2)->first();
if ($mineruDone['result']['page_count'] !== 1
    || $mineruDone['result']['images_count'] !== 1
    || $mineruDone['usage']['provider'] !== 'mineru'
    || ! $savedImg || $savedImg->filename !== 'fig_01.png' || (int) $savedImg->page_number !== 1
    || ! $analysisRow || ! str_contains((string) $analysisRow->markdown, '![](images/fig_01.png)') && ! str_contains((string) $analysisRow->markdown, '](images/fig_01.png)')
    || ! str_contains((string) $analysisRow->markdown, '<table><tr><td>¿Qué personajes participan?</td><td></td></tr></table>')) {
    throw new RuntimeException('Extracción MinerU incompleta');
}

// End-to-end Python MinerU microservice smoke test (POST /parse -> GET /parse/{job_id} -> GET /assets/...)
$pyHttp = new Factory();
$pyHttp->preventStrayRequests();
$pyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
$pyHttp->fake([
    'generativelanguage.googleapis.com/*' => $pyHttp->sequence()->push(decision([[1, 'chapter', 'Escritura creativa']])),
    'mineru.local:8000/parse' => $pyHttp->response(['job_id' => 'abcdef1234567890', 'short_id' => 'doc123', 'tier' => 'standard', 'status' => 'pending']),
    'mineru.local:8000/parse/abcdef1234567890' => $pyHttp->sequence()
        ->push(['job_id' => 'abcdef1234567890', 'status' => 'running', 'pages' => [], 'images' => []])
        ->push([
            'job_id' => 'abcdef1234567890',
            'status' => 'done',
            'page_count' => 1,
            'pages' => [['page' => 1, 'markdown' => "## Escritura creativa\n\n![Figura](images/p1-b3.png)", 'header' => '', 'footer' => '']],
            'images' => [['filename' => 'p1-b3.png', 'page_number' => 1, 'caption' => 'Figura', 'mime_type' => 'image/png', 'asset_path' => '/assets/abcdef1234567890/p1-b3.png']],
        ]),
    'mineru.local:8000/assets/abcdef1234567890/p1-b3.png' => $pyHttp->response($pyPng, 200, ['Content-Type' => 'image/png']),
]);
$pyApi = new Api($conn, $pyHttp, '', $mineruStorage, new Ingestion\PageInterpreter($pyHttp, 'test', 'test'), '', 'https://mineru.net/api/v4', 'http://mineru.local:8000', 'internal-secret');
$pyUpload = $pyApi->handle('upload', ['tier' => 'standard', 'extract_images' => true], $file);
if ($pyUpload['result']['parse_job'] !== 'mineru-py:abcdef1234567890') {
    throw new RuntimeException('Fallo en subida al servicio Python MinerU');
}
$conn->table('materials')->insert([
    'id' => 3,
    'parse_job' => $pyUpload['result']['parse_job'],
    'parse_options' => $pyUpload['result']['parse_options'],
]);
$pyTask = ['materialId' => 3, 'job' => 'mineru-py:abcdef1234567890'];
if ($pyApi->handle('result', $pyTask)['result'] !== null) {
    throw new RuntimeException('Estado pendiente del servicio Python MinerU no reconocido');
}
$pyDone = $pyApi->handle('result', $pyTask);
$pyImg = $conn->table('book_images')->where('material_id', 3)->first();
if ($pyDone['result']['page_count'] !== 1 || $pyDone['result']['images_count'] !== 1 || ! $pyImg || $pyImg->filename !== 'p1-b3.png') {
    throw new RuntimeException('Extracción del servicio Python MinerU incompleta');
}
echo "OK\n";
