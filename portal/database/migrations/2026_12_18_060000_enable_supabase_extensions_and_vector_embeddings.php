<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Extensiones clave de Supabase / PostgreSQL para búsqueda vectorial, híbrida y clave-valor
        foreach (['vector', 'pg_trgm', 'unaccent', 'hstore'] as $ext) {
            DB::statement("CREATE EXTENSION IF NOT EXISTS \"{$ext}\"");
        }

        // Columna vectorial (768 dims, compatible con gemini-embedding-001) e índice HNSW coseno en book_chunks
        DB::statement('ALTER TABLE book_chunks ADD COLUMN IF NOT EXISTS embedding vector(768)');
        DB::statement('CREATE INDEX IF NOT EXISTS book_chunks_embedding_hnsw_idx ON book_chunks USING hnsw (embedding vector_cosine_ops)');

        // Columna de búsqueda textual en español (keyword search) + índice GIN para búsqueda híbrida (vector + FTS)
        DB::statement("ALTER TABLE book_chunks ADD COLUMN IF NOT EXISTS fts tsvector GENERATED ALWAYS AS (to_tsvector('spanish', coalesce(heading_path, '') || ' ' || coalesce(content, ''))) STORED");
        DB::statement('CREATE INDEX IF NOT EXISTS book_chunks_fts_gin_idx ON book_chunks USING gin (fts)');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS book_chunks_fts_gin_idx');
        DB::statement('ALTER TABLE book_chunks DROP COLUMN IF EXISTS fts');
        DB::statement('DROP INDEX IF EXISTS book_chunks_embedding_hnsw_idx');
        DB::statement('ALTER TABLE book_chunks DROP COLUMN IF EXISTS embedding');
    }
};
