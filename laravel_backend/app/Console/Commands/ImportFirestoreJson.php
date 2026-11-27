<?php

namespace App\Console\Commands;

use App\Services\DocumentStore;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use JsonException;

class ImportFirestoreJson extends Command
{
    protected $signature = 'firestore:import-json {file : JSON file or directory of chunk files mapping Firestore paths to data}';

    protected $description = 'Import JSON Firestore documents or chunks into the MySQL document store.';

    public function handle(DocumentStore $documents): int
    {
        $file = $this->argument('file');
        if (is_dir($file)) {
            $files = glob(rtrim($file, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'*.json') ?: [];
            sort($files, SORT_NATURAL);
        } elseif (is_file($file)) {
            $files = [$file];
        } else {
            $files = [];
        }

        if ($files === []) {
            $this->error('The JSON export file or directory does not exist, is unreadable, or contains no JSON chunks.');

            return self::FAILURE;
        }

        $totalImported = 0;
        foreach ($files as $chunkFile) {
            if (! is_readable($chunkFile)) {
                $this->error("The JSON export file cannot be read: {$chunkFile}");

                return self::FAILURE;
            }

            try {
                $records = json_decode(file_get_contents($chunkFile), true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                $this->error("The file is not valid JSON ({$chunkFile}): ".$exception->getMessage());

                return self::FAILURE;
            }
            if (! is_array($records) || array_is_list($records)) {
                $this->error("Expected a JSON object whose keys are document paths: {$chunkFile}");

                return self::FAILURE;
            }

            DB::transaction(function () use ($records, $documents): void {
                foreach ($records as $path => $data) {
                    if (! is_string($path) || ! is_array($data)) {
                        throw new \InvalidArgumentException('Each entry must have a document path and object data.');
                    }
                    $documents->set($path, $this->normalizeTimestamps($data));
                }
            });

            $totalImported += count($records);
            $this->line('Imported '.count($records).' documents from '.basename($chunkFile).'.');
        }

        $this->info("Imported {$totalImported} Firestore documents.");
        $this->warn('Firebase Auth password hashes and Storage objects are not included in this JSON import.');

        return self::SUCCESS;
    }

    private function normalizeTimestamps(array $data): array
    {
        foreach ($data as $key => $value) {
            if (! is_array($value)) {
                continue;
            }
            if (! array_is_list($value)) {
                $seconds = $value['seconds'] ?? $value['_seconds'] ?? null;
                $nanoseconds = $value['nanoseconds'] ?? $value['_nanoseconds'] ?? 0;
                if (is_numeric($seconds) && is_numeric($nanoseconds)
                    && count(array_diff(array_keys($value), ['seconds', '_seconds', 'nanoseconds', '_nanoseconds'])) === 0) {
                    $microseconds = (int) floor((int) $nanoseconds / 1000);
                    $timestamp = DateTimeImmutable::createFromFormat(
                        'U.u',
                        sprintf('%d.%06d', (int) $seconds, $microseconds),
                        new DateTimeZone('UTC'),
                    );
                    if ($timestamp) {
                        $data[$key] = $timestamp->format(DateTimeInterface::ATOM);

                        continue;
                    }
                }
            }
            $data[$key] = array_is_list($value)
                ? array_map(fn (mixed $item): mixed => is_array($item) ? $this->normalizeTimestamps($item) : $item, $value)
                : $this->normalizeTimestamps($value);
        }

        return $data;
    }
}
