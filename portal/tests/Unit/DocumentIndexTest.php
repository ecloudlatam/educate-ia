<?php

namespace Tests\Unit;

use App\Documents\Application\BuildDocumentIndex;
use App\Documents\Application\Ports\IndexStore;
use App\Documents\Application\Ports\PageAnalysis;
use App\Documents\Domain\IndexPolicy;
use PHPUnit\Framework\TestCase;

final class DocumentIndexTest extends TestCase
{
    public function test_cached_chapter_and_new_page_share_context_without_laravel(): void
    {
        $store = $this->createMock(IndexStore::class);
        $store->method('cached')->willReturn([1 => json_encode(['segments' => [
            ['action' => 'chapter', 'title' => 'Lengua', 'start' => 1],
        ]])]);
        $model = $this->createMock(PageAnalysis::class);
        $model->method('modelName')->willReturn('fake');
        $model->expects($this->once())->method('interpretBatch')->willReturnCallback(function ($batch) {
            self::assertSame([2], array_column($batch, 'page'));
            self::assertSame('Lengua', $batch[0]['context']['chapter']);

            return [2 => ['segments' => [
                ['action' => 'section', 'title' => 'Lectura', 'start' => 1],
                ['action' => 'skip', 'start' => 2],
            ]]];
        });
        $store->expects($this->once())->method('saveAnalyses');
        $store->expects($this->once())->method('publish')->willReturnCallback(function ($id, $revision, $sections, $chunks, $max) {
            self::assertSame(['Lengua', 'Lectura'], array_column($sections, 'title'));
            self::assertSame('Lengua › Lectura', $chunks[1]['heading_path']);
            self::assertSame('Texto', $chunks[1]['content']);
            self::assertSame(2, $sections[0]['page_end']);

            return ['page_count' => $max];
        });
        $builder = new BuildDocumentIndex($store, $model, new IndexPolicy);
        self::assertSame(['page_count' => 2], $builder->indexPages(7, [
            ['page' => 2, 'markdown' => "Texto\nPie editorial"],
            ['page' => 1, 'markdown' => 'Introducción'],
        ]));
    }
}
