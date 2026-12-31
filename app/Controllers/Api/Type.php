<?php

namespace App\Controllers\Api;

use App\Models\TypeModel;

/**
 * Recurso "types" do catálogo. Veja TaxonomyController para as regras comuns.
 */
class Type extends TaxonomyController
{
    protected string $modelClass  = TypeModel::class;
    protected ?string $usageTable = 'mangas';
    protected ?string $usageColumn = 'type_id';
}
