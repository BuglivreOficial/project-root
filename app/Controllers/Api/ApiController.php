<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Libraries\AgeGate;
use App\Models\ChapterModel;
use App\Models\MangaModel;
use App\Traits\CatalogHelpers;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\I18n\Time;

/**
 * Base comum dos controllers da API de catálogo.
 *
 * Centraliza o ResponseTrait, os helpers do catálogo e ajusta o status de
 * erro de validação para 422 (o default do framework é 400).
 */
abstract class ApiController extends BaseController
{
    use ResponseTrait;
    use CatalogHelpers;

    /**
     * Erros de validação de campos respondem 422, conforme o contrato da API.
     *
     * @param array<string, string>|string $errors
     */
    protected function failValidationErrors($errors, ?string $code = null, string $message = '')
    {
        return $this->fail($errors, 422, $code, $message);
    }

    protected function canViewAdult(): bool
    {
        return AgeGate::canViewAdult(auth()->user());
    }

    protected function isManager(): bool
    {
        return AgeGate::isManager(auth()->user());
    }

    /**
     * Mangás de cada coleção, em ordem de leitura e só os que o usuário pode ver.
     *
     * @param list<int|string> $collectionIds
     *
     * @return array<int, list<array<string, mixed>>>
     */
    protected function collectionParts(array $collectionIds): array
    {
        if ($collectionIds === []) {
            return [];
        }

        $rows = db_connect()->query(
            $this->sql('SELECT cm.collection_id, m.id, m.cover, m.adult, n.name,'
                . ' (SELECT c.id FROM {chapters} c WHERE c.manga_id = m.id AND c.deleted_at IS NULL ORDER BY c.number LIMIT 1) AS first_chapter_id'
                . ' FROM {collection_mangas} cm JOIN {mangas} m ON m.id = cm.manga_id AND m.deleted_at IS NULL'
                . ' LEFT JOIN {manga_names} n ON n.manga_id = m.id AND n.is_primary = 1'
                . ' WHERE cm.collection_id IN ?' . ($this->canViewAdult() ? '' : ' AND m.adult = 0')
                . ' ORDER BY cm.collection_id, cm.position, m.id'),
            [$collectionIds],
        )->getResultArray();

        $parts = [];
        foreach ($rows as $row) {
            $id                = (int) $row['collection_id'];
            [$cover, $coverUrl] = $this->mediaFields($row['cover']);

            $parts[$id][] = [
                'id'               => (int) $row['id'],
                'primary_name'     => $row['name'],
                'cover'            => $cover,
                'cover_url'        => $coverUrl,
                'adult'            => (bool) $row['adult'],
                'position'         => count($parts[$id] ?? []) + 1,
                'first_chapter_id' => $row['first_chapter_id'] === null ? null : (int) $row['first_chapter_id'],
            ];
        }

        return $parts;
    }

    /**
     * Coleções de um mangá, da mais antiga para a mais nova, com todas as partes visíveis.
     *
     * @return list<array{id: int, name: string, mangas: list<array<string, mixed>>}>
     */
    protected function collectionsOf(int $mangaId): array
    {
        $rows = db_connect()->table('collection_mangas cm')->select('c.id, c.name')
            ->join('collections c', 'c.id = cm.collection_id AND c.deleted_at IS NULL')
            ->where('cm.manga_id', $mangaId)->orderBy('c.id')->get()->getResultArray();
        $parts = $this->collectionParts(array_column($rows, 'id'));

        return array_map(static fn (array $row): array => [
            'id'     => (int) $row['id'],
            'name'   => $row['name'],
            'mangas' => $parts[(int) $row['id']] ?? [],
        ], $rows);
    }

    /** Aceita true/false do JSON e 1/0 de formulário ou da URL; null quando não é nenhum deles. */
    protected function boolean(mixed $value): ?bool
    {
        return match ($value) {
            true, 1, '1', 'true'    => true,
            false, 0, '0', 'false' => false,
            default                 => null,
        };
    }

    /**
     * Mangá que o usuário pode ver. O 18+ responde como se não existisse para quem não tem idade.
     */
    protected function visibleManga(int $id): ?array
    {
        $manga = (new MangaModel())->find($id);

        return $manga !== null && (! $manga['adult'] || $this->canViewAdult()) ? $manga : null;
    }

    /**
     * Capítulo que o usuário pode abrir: nem ele nem o mangá estão na lixeira, e a idade permite.
     */
    protected function activeChapter(int $id): ?array
    {
        $chapter = (new ChapterModel())->find($id);

        return $chapter !== null && $this->visibleManga((int) $chapter['manga_id']) !== null ? $chapter : null;
    }

    /**
     * Data do banco em ISO 8601 com fuso, para o app converter ao horário do aparelho.
     */
    protected function isoDate(?string $date): ?string
    {
        return $date === null ? null : Time::parse($date)->format(DATE_ATOM);
    }

    /** SQL escrito à mão: troca {tabela} pelo nome com o prefixo configurado no banco. */
    protected function sql(string $sql): string
    {
        return preg_replace_callback('/\{(\w+)\}/', static fn (array $m) => db_connect()->prefixTable($m[1]), $sql);
    }
}
