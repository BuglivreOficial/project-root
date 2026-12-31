<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Traits\CatalogHelpers;
use CodeIgniter\API\ResponseTrait;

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
}
