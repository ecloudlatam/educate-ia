<?php

use Illuminate\Database\Capsule\Manager;
use Illuminate\Http\Client\Factory;
use Ingestion\Api;
use Ingestion\Mineru\CreateBatchUploadRequest;
use Ingestion\Mineru\DownloadZipRequest;
use Ingestion\Mineru\GetBatchResultRequest;
use Ingestion\Mineru\MineruConnector;
use Ingestion\Mineru\UploadPresignedFileRequest;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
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
    INSERT INTO materials (id, parse_job) VALUES (1, "batch-mineru-1");
    CREATE TABLE book_images (id INTEGER PRIMARY KEY, material_id INTEGER, section_id INTEGER, page_number INTEGER,
        filename TEXT, storage_path TEXT, mime_type TEXT, size_bytes INTEGER, caption TEXT, created_at TEXT);
    CREATE TABLE book_sections (id INTEGER PRIMARY KEY, material_id INTEGER, parent_id INTEGER,
        position INTEGER, level INTEGER, title TEXT, page_start INTEGER, page_end INTEGER,
        char_count INTEGER, token_estimate INTEGER);
    CREATE TABLE book_chunks (id INTEGER PRIMARY KEY, material_id INTEGER, section_id INTEGER,
        page_number INTEGER, position INTEGER, heading_path TEXT, content TEXT, token_estimate INTEGER);
');

$fakePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
$tmpZip = tempnam(sys_get_temp_dir(), 'mineru_smoke_');
$zip = new ZipArchive();
$zip->open($tmpZip, ZipArchive::OVERWRITE);
$zip->addFromString('book_content_list.json', json_encode([
    ['type' => 'text', 'text' => 'Contenido: Álgebra, página 2. Geometría, página 20.', 'page_idx' => 0],
    ['type' => 'text', 'text' => 'Álgebra', 'text_level' => 1, 'page_idx' => 1],
    ['type' => 'image', 'img_path' => 'images/p2-b1.png', 'image_caption' => ['Figura'], 'page_idx' => 1],
    ['type' => 'text', 'text' => 'Una ecuación es una igualdad.', 'page_idx' => 1],
    ['type' => 'discarded', 'text' => '1', 'page_idx' => 1],
    ['type' => 'text', 'text' => 'Resuelve x + 2 = 4.', 'page_idx' => 2],
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
$zip->addFromString('images/p2-b1.png', $fakePng);
$zip->close();
$zipBytes = (string) file_get_contents($tmpZip);
@unlink($tmpZip);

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
        ->push(decision([[1, 'chapter', 'Álgebra'], [4, 'section', 'Ecuaciones']]))
        ->push(decision([[1, 'continue', '']]))
        ->push(decision([[8, 'chapter', 'Inválido']])),
]);

$putHasContentType = null;
$polls = 0;
$mockClient = new MockClient([
    CreateBatchUploadRequest::class => MockResponse::make([
        'code' => 0, 'msg' => 'ok',
        'data' => ['batch_id' => 'batch-mineru-1', 'file_urls' => ['https://oss.mineru.test/upload-1']],
    ]),
    UploadPresignedFileRequest::class => function ($pending) use (&$putHasContentType) {
        $putHasContentType = $pending->headers()->get('Content-Type') !== null;

        return MockResponse::make('', 200);
    },
    GetBatchResultRequest::class => function () use (&$polls) {
        $polls++;

        return $polls === 1
            ? MockResponse::make(['code' => 0, 'data' => ['extract_result' => [['state' => 'running']]]])
            : MockResponse::make(['code' => 0, 'data' => ['extract_result' => [['state' => 'done', 'full_zip_url' => 'https://cdn.mineru.test/result.zip']]]]);
    },
    DownloadZipRequest::class => MockResponse::make($zipBytes, 200, ['Content-Type' => 'application/zip']),
]);

$mineru = (new MineruConnector('mineru-test-key'))->withMockClient($mockClient);
$storage = sys_get_temp_dir().'/mineru_smoke_'.bin2hex(random_bytes(4));
$api = new Api($conn, $http, 'mineru-test-key', $storage, new Ingestion\PageInterpreter($http, 'test', 'test'), $mineru);

$tmp = tmpfile();
fwrite($tmp, "%PDF-1.4\n%%EOF");
$file = new UploadedFile(stream_get_meta_data($tmp)['uri'], 'example.pdf', null, null, true);

$upload = $api->handle('upload', ['tier' => 'vlm', 'extract_images' => true], $file);
if ($putHasContentType !== false || $upload['result']['parse_job'] !== 'batch-mineru-1') {
    throw new RuntimeException('Fallo en subida MinerU');
}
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
