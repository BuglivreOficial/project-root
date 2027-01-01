<?php

declare(strict_types=1);

namespace App\Commands;

use App\Libraries\MediaStorage;
use App\Models\ChapterModel;
use App\Models\MangaModel;
use App\Models\PageModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\I18n\Time;
use Throwable;

/**
 * Exclui definitivamente os itens do catálogo cujo soft delete venceu
 * (purge_at <= agora): mangás, capítulos, páginas e taxonomias.
 *
 * Deve rodar uma vez por dia (ver doc/crons.md).
 */
class PurgeCatalog extends BaseCommand
{
    protected $group       = 'Catalog';
    protected $name        = 'catalog:purge';
    protected $description = 'Exclui definitivamente itens do catálogo com purge_at vencido.';

    private MediaStorage $storage;

    public function run(array $params)
    {
        $now              = Time::now()->format('Y-m-d H:i:s');
        $this->storage    = new MediaStorage();

        $mangas    = $this->purgeMangas($now);
        $chapters  = $this->purgeChapters($now);
        $taxonomy  = $this->purgeTaxonomies($now);

        CLI::write(sprintf(
            'Mangás: %d, capítulos: %d, tipos/autores/categorias/coleções: %d.',
            $mangas,
            $chapters,
            $taxonomy,
        ));
    }

    private function purgeMangas(string $now): int
    {
        $model  = new MangaModel();
        $db     = db_connect();
        $purged = 0;

        foreach ($model->onlyDeleted()->where('purge_at <=', $now)->findAll() as $manga) {
            $id         = (int) $manga['id'];
            $chapterIds = array_column(
                (new ChapterModel())->withDeleted()->where('manga_id', $id)->findAll(),
                'id',
            );
            $files = $chapterIds === []
                ? []
                : array_column((new PageModel())->whereIn('chapter_id', $chapterIds)->findAll(), 'image');

            $db->transBegin();

            try {
                $db->table('manga_names')->where('manga_id', $id)->delete();
                $db->table('manga_categories')->where('manga_id', $id)->delete();

                if ($chapterIds !== []) {
                    $db->table('pages')->whereIn('chapter_id', $chapterIds)->delete();
                    $db->table('chapters')->where('manga_id', $id)->delete();
                }

                $model->delete($id, true);
                $db->transCommit();
            } catch (Throwable $e) {
                $db->transRollback();
                log_message('error', 'catalog:purge mangá ' . $id . ': ' . $e->getMessage());

                continue;
            }

            $this->deleteFiles(array_merge([$manga['cover']], $files));
            $purged++;
        }

        return $purged;
    }

    private function purgeChapters(string $now): int
    {
        $model  = new ChapterModel();
        $db     = db_connect();
        $purged = 0;

        foreach ($model->onlyDeleted()->where('purge_at <=', $now)->findAll() as $chapter) {
            $id    = (int) $chapter['id'];
            $files = array_column((new PageModel())->where('chapter_id', $id)->findAll(), 'image');

            $db->transBegin();

            try {
                $db->table('pages')->where('chapter_id', $id)->delete();
                $model->delete($id, true);
                $db->transCommit();
            } catch (Throwable $e) {
                $db->transRollback();
                log_message('error', 'catalog:purge capítulo ' . $id . ': ' . $e->getMessage());

                continue;
            }

            $this->deleteFiles($files);
            $purged++;
        }

        return $purged;
    }

    /**
     * Remove coleções vencidas e os tipos, autores e categorias vencidos que já não estão em uso.
     * Referências em uso permanecem (a FK impede a remoção e o item é mantido).
     */
    private function purgeTaxonomies(string $now): int
    {
        $db   = db_connect();
        $done = 0;

        // Excluir a coleção só desfaz a ligação (a FK apaga os vínculos); os mangás ficam
        $db->table('collections')->where('deleted_at IS NOT NULL')->where('purge_at <=', $now)->delete();
        $done += $db->affectedRows();

        $targets = [
            ['types', 'mangas', 'type_id'],
            ['authors', 'mangas', 'author_id'],
            ['categories', 'manga_categories', 'category_id'],
        ];

        foreach ($targets as [$table, $usageTable, $usageColumn]) {
            $rows = $db->table($table)->where('deleted_at IS NOT NULL')
                ->where('purge_at <=', $now)->get()->getResultArray();

            foreach ($rows as $row) {
                $id = (int) $row['id'];

                if ((int) $db->table($usageTable)->where($usageColumn, $id)->countAllResults() > 0) {
                    continue;
                }

                try {
                    $db->table($table)->where('id', $id)->delete();
                    $done++;
                } catch (Throwable $e) {
                    log_message('error', 'catalog:purge ' . $table . ' ' . $id . ': ' . $e->getMessage());
                }
            }
        }

        return $done;
    }

    /**
     * @param list<string|null> $paths
     */
    private function deleteFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if (is_string($path) && $path !== '' && ! str_starts_with($path, 'http')) {
                $this->storage->delete($path);
            }
        }
    }
}
