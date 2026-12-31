<?php

namespace App\Controllers\Api;

use App\Models\AuthorModel;

/**
 * Recurso "authors" do catálogo. Veja TaxonomyController para as regras comuns.
 */
class Author extends TaxonomyController
{
    protected string $modelClass   = AuthorModel::class;
    protected ?string $usageTable  = 'mangas';
    protected ?string $usageColumn = 'author_id';
}
