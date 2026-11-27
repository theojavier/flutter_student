<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class DocumentStore
{
    public function get(string $path): ?array
    {
        $document = DB::table('firestore_documents')->where('path', $path)->first();

        return $document ? (array) json_decode($document->data, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    public function set(string $path, array $data, bool $merge = false): void
    {
        $parts = explode('/', trim($path, '/'));
        if (count($parts) < 2 || count($parts) % 2 !== 0 || in_array('', $parts, true)) {
            throw new InvalidArgumentException('Document paths must alternate collection and document IDs.');
        }

        $documentId = array_pop($parts);
        $collectionName = array_pop($parts);
        $parentPath = implode('/', $parts);
        $path = trim($path, '/');
        $existingRow = DB::table('firestore_documents')->where('path', $path)->first();
        $before = $existingRow
            ? (array) json_decode($existingRow->data, true, flags: JSON_THROW_ON_ERROR)
            : null;
        $payload = $merge ? $this->mergeMaps($before ?? [], $data) : $data;
        $now = now();

        DB::table('firestore_documents')->updateOrInsert(
            ['path' => $path],
            [
                'parent_path' => $parentPath,
                'collection_name' => $collectionName,
                'document_id' => $documentId,
                'data' => json_encode($payload, JSON_THROW_ON_ERROR),
                'updated_at' => $now,
                'created_at' => $existingRow?->created_at ?? $now,
            ],
        );
    }

    public function delete(string $path): bool
    {
        $path = trim($path, '/');

        return DB::table('firestore_documents')->where('path', $path)->delete() > 0;
    }

    public function children(string $collectionPath): Collection
    {
        $parts = explode('/', trim($collectionPath, '/'));
        if (count($parts) % 2 !== 1 || in_array('', $parts, true)) {
            throw new InvalidArgumentException('Collection paths must alternate collection and document IDs.');
        }
        $collectionName = array_pop($parts);
        $parentPath = implode('/', $parts);

        return DB::table('firestore_documents')
            ->where('parent_path', $parentPath)
            ->where('collection_name', $collectionName)
            ->orderBy('document_id')
            ->get()
            ->mapWithKeys(fn (object $document): array => [
                $document->document_id => (array) json_decode($document->data, true, flags: JSON_THROW_ON_ERROR),
            ]);
    }

    public function query(string $collectionPath, callable $predicate): Collection
    {
        return $this->children($collectionPath)->filter($predicate);
    }

    private function mergeMaps(array $existing, array $incoming): array
    {
        foreach ($incoming as $key => $value) {
            if (is_array($value)
                && ! array_is_list($value)
                && is_array($existing[$key] ?? null)
                && ! array_is_list($existing[$key])) {
                $existing[$key] = $this->mergeMaps($existing[$key], $value);
            } else {
                $existing[$key] = $value;
            }
        }

        return $existing;
    }
}
