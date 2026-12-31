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
