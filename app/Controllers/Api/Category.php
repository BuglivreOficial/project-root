<?php

namespace App\Controllers\Api;

use App\Models\CategoryModel;

/**
 * Recurso "categories" do catálogo. Veja TaxonomyController para as regras comuns.
 * Aceita também o campo opcional "description".
 */
class Category extends TaxonomyController
{
    protected string $modelClass   = CategoryModel::class;
    protected ?string $usageTable  = 'manga_categories';
    protected ?string $usageColumn = 'category_id';

    protected array $extraRules = [
        'description' => 'permit_empty|string|max_length[255]',
    ];
}
