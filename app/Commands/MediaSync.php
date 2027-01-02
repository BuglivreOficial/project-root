<?php

declare(strict_types=1);

namespace App\Commands;

use App\Libraries\MediaStorage;
use App\Libraries\R2Client;
use App\Libraries\StorageException;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Media;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Copia public/uploads para o R2 e confere se toda imagem citada no banco está lá.
 * Não apaga nada, nem no disco nem no bucket, e pode ser repetido.
 */
class MediaSync extends BaseCommand
{
    private const BATCH = 50;
    private const MIMES = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    protected $group       = 'Catalog';
    protected $name        = 'media:sync';
    protected $description = 'Copia as imagens de public/uploads para o R2 e confere com o banco.';
    protected $usage       = 'media:sync [--check]';
    protected $options     = ['--check' => 'Só confere, sem enviar nada.'];

    public function run(array $params)
    {
        try {
            return $this->sync(array_key_exists('check', $params) || CLI::getOption('check') !== null);
        } catch (StorageException $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }
    }

    private function sync(bool $onlyCheck): int
    {
        $client  = new R2Client(config(Media::class));
        $local   = $this->localFiles();
        $remote  = $client->all();
        $pending = array_filter(
            $local,
            static fn (array $file, string $key) => ($remote[$key] ?? null) !== $file['size'],
            ARRAY_FILTER_USE_BOTH,
        );

        CLI::write(sprintf('No disco: %d. Já no R2: %d. Faltam enviar: %d.', count($local), count($local) - count($pending), count($pending)));

        if (! $onlyCheck && $pending !== []) {
            $sent = 0;

            foreach (array_chunk($pending, self::BATCH, true) as $batch) {
                $client->put($batch);
                $sent += count($batch);
                CLI::write('Enviados: ' . $sent . '/' . count($pending));
            }

            $remote = $client->all();
        }

        $missing = array_values(array_filter($this->referenced(), static fn (string $key) => ! isset($remote[$key])));

        if ($missing !== []) {
            CLI::error(count($missing) . ' imagem(ns) do banco não está(ão) no R2. Primeiras:');

            foreach (array_slice($missing, 0, 20) as $key) {
                CLI::write('  ' . $key);
            }

            return EXIT_ERROR;
        }

        CLI::write('Todas as imagens citadas no banco estão no R2.', 'green');

        return EXIT_SUCCESS;
    }

    /**
     * @return array<string, array{path: string, mime: string, size: int}>
     */
    private function localFiles(): array
    {
        $base = (new MediaStorage())->basePath();

        if (! is_dir($base)) {
            return [];
        }

        $files = [];
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));

        foreach ($items as $item) {
            $mime = self::MIMES[strtolower($item->getExtension())] ?? null;

            if ($mime === null || ! $item->isFile()) {
                continue;
            }

            $key         = str_replace('\\', '/', substr($item->getPathname(), strlen($base) + 1));
            $files[$key] = ['path' => $item->getPathname(), 'mime' => $mime, 'size' => $item->getSize()];
        }

        ksort($files);

        return $files;
    }

    /**
     * Caminhos das capas e páginas guardadas por nós (URLs externas ficam de fora).
     *
     * @return list<string>
     */
    private function referenced(): array
    {
        $db    = db_connect();
        $paths = [];

        foreach ([['mangas', 'cover'], ['pages', 'image']] as [$table, $column]) {
            $rows = $db->table($table)->select($column)
                ->where($column . ' IS NOT NULL')->where($column . ' !=', '')->notLike($column, 'http', 'after')
                ->get()->getResultArray();

            foreach ($rows as $row) {
                $paths[ltrim((string) $row[$column], '/')] = true;
            }
        }

        return array_map('strval', array_keys($paths));
    }
}
