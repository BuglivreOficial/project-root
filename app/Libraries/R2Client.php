<?php

declare(strict_types=1);

namespace App\Libraries;

use Config\Media;
use CurlHandle;

/**
 * Cliente mínimo do Cloudflare R2 (API S3, assinatura AWS SigV4):
 * envia, apaga e lista objetos, com várias requisições simultâneas.
 */
final class R2Client
{
    private const ATTEMPTS   = 3;
    private const EMPTY_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    public function __construct(private readonly Media $config)
    {
        foreach (['endpoint', 'bucket', 'accessKey', 'secretKey'] as $key) {
            if ($config->{$key} === '') {
                throw new StorageException('Configuração do R2 incompleta no .env: ' . $key . '.');
            }
        }
    }

    /**
     * Envia arquivos. Se algum falhar, lança exceção (os demais podem ter sido enviados).
     *
     * @param array<string, array{path: string, mime: string}> $files chave no bucket => arquivo
     */
    public function put(array $files): void
    {
        $requests = [];

        foreach ($files as $key => $file) {
            $requests[] = ['method' => 'PUT', 'key' => (string) $key] + $file;
        }

        $this->send($requests);
    }

    /**
     * Apaga objetos. Apagar uma chave inexistente não é erro.
     *
     * @param list<string> $keys
     */
    public function delete(array $keys): void
    {
        $this->send(array_map(static fn (string $key) => ['method' => 'DELETE', 'key' => $key], $keys));
    }

    /**
     * Lista todos os objetos do bucket.
     *
     * @return array<string, int> chave => tamanho em bytes
     */
    public function all(): array
    {
        $objects = [];
        $token   = null;

        do {
            $query = ['list-type' => '2'];

            if ($token !== null) {
                $query['continuation-token'] = $token;
            }

            $body = $this->send([['method' => 'GET', 'key' => '', 'query' => $query]])[0];
            $xml  = @simplexml_load_string($body);

            if ($xml === false) {
                throw new StorageException('Resposta inválida do R2 ao listar os arquivos.');
            }

            foreach ($xml->Contents as $item) {
                $objects[(string) $item->Key] = (int) $item->Size;
            }

            $token = (string) $xml->IsTruncated === 'true' ? (string) $xml->NextContinuationToken : null;
        } while ($token !== null && $token !== '');

        return $objects;
    }

    /**
     * Executa as requisições, no máximo "concurrency" por vez, repetindo falhas temporárias.
     *
     * @param list<array<string, mixed>> $requests
     *
     * @return array<int, string> corpo das respostas, no índice de cada requisição
     */
    private function send(array $requests): array
    {
        $bodies = [];
        $errors = [];
        $queue  = array_map(static fn (int $i) => [$i, 1], array_keys($requests));
        $active = [];
        $multi  = curl_multi_init();

        while ($queue !== [] || $active !== []) {
            while ($queue !== [] && count($active) < max(1, $this->config->concurrency)) {
                [$index, $attempt] = array_shift($queue);
                [$handle, $stream] = $this->handle($requests[$index]);

                curl_multi_add_handle($multi, $handle);
                $active[spl_object_id($handle)] = [$index, $attempt, $stream];
            }

            curl_multi_exec($multi, $running);

            while ($info = curl_multi_info_read($multi)) {
                $handle                      = $info['handle'];
                [$index, $attempt, $stream] = $active[spl_object_id($handle)];
                unset($active[spl_object_id($handle)]);

                $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                $body   = (string) curl_multi_getcontent($handle);
                $error  = curl_error($handle);

                curl_multi_remove_handle($multi, $handle);
                curl_close($handle);

                if ($stream !== null) {
                    fclose($stream);
                }

                if ($info['result'] === CURLE_OK && $status >= 200 && $status < 300) {
                    $bodies[$index] = $body;

                    continue;
                }

                $temporary = $status === 0 || $status === 429 || $status >= 500;

                if ($temporary && $attempt < self::ATTEMPTS) {
                    usleep(200_000 * $attempt);
                    $queue[] = [$index, $attempt + 1];

                    continue;
                }

                $code     = preg_match('#<Code>([^<]+)</Code>#', $body, $match) === 1 ? $match[1] : $error;
                $errors[] = trim($requests[$index]['method'] . ' ' . $requests[$index]['key'] . ': HTTP ' . $status . ' ' . $code);
            }

            if ($active !== []) {
                curl_multi_select($multi, 0.2);
            }
        }

        curl_multi_close($multi);

        if ($errors !== []) {
            throw new StorageException('R2: ' . count($errors) . ' falha(s). Primeira: ' . $errors[0]);
        }

        return $bodies;
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return array{0: CurlHandle, 1: resource|null}
     */
    private function handle(array $request): array
    {
        $path  = '/' . rawurlencode($this->config->bucket);
        $path .= $request['key'] === '' ? '' : '/' . str_replace('%2F', '/', rawurlencode($request['key']));
        $query = $request['query'] ?? [];
        ksort($query);
        $query = http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        $options = [
            CURLOPT_URL            => $this->config->endpoint . $path . ($query === '' ? '' : '?' . $query),
            CURLOPT_CUSTOMREQUEST  => $request['method'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $this->config->timeout,
        ];
        $headers = [];
        $hash    = self::EMPTY_HASH;
        $stream  = null;

        if (isset($request['path'])) {
            $stream = @fopen($request['path'], 'rb');
            $hash   = @hash_file('sha256', $request['path']);

            if ($stream === false || $hash === false) {
                throw new StorageException('Não foi possível ler o arquivo a enviar.');
            }

            $options[CURLOPT_UPLOAD]     = true;
            $options[CURLOPT_INFILE]     = $stream;
            $options[CURLOPT_INFILESIZE] = filesize($request['path']);
            $headers                     = [
                // O nome é aleatório e nunca é reutilizado, então o cache pode ser longo.
                'cache-control' => 'public, max-age=31536000, immutable',
                'content-type'  => $request['mime'],
            ];
        }

        $lines = ['Expect:'];

        foreach ($this->sign($request['method'], $path, $query, $headers, $hash) as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        $handle = curl_init();
        curl_setopt_array($handle, $options + [CURLOPT_HTTPHEADER => $lines]);

        return [$handle, $stream];
    }

    /**
     * Assinatura AWS SigV4 (região "auto", serviço "s3").
     *
     * @param array<string, string> $headers
     *
     * @return array<string, string>
     */
    private function sign(string $method, string $path, string $query, array $headers, string $hash): array
    {
        $now   = gmdate('Ymd\THis\Z');
        $day   = substr($now, 0, 8);
        $scope = $day . '/auto/s3/aws4_request';
        $port  = parse_url($this->config->endpoint, PHP_URL_PORT);

        $headers['host']                 = parse_url($this->config->endpoint, PHP_URL_HOST) . ($port ? ':' . $port : '');
        $headers['x-amz-content-sha256'] = $hash;
        $headers['x-amz-date']           = $now;
        ksort($headers);

        $canonical = '';

        foreach ($headers as $name => $value) {
            $canonical .= $name . ':' . $value . "\n";
        }

        $signed  = implode(';', array_keys($headers));
        $request = implode("\n", [$method, $path, $query, $canonical, $signed, $hash]);
        $toSign  = implode("\n", ['AWS4-HMAC-SHA256', $now, $scope, hash('sha256', $request)]);

        $key = 'AWS4' . $this->config->secretKey;

        foreach ([$day, 'auto', 's3', 'aws4_request'] as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }

        $headers['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $this->config->accessKey . '/' . $scope
            . ', SignedHeaders=' . $signed . ', Signature=' . hash_hmac('sha256', $toSign, $key);

        return $headers;
    }
}
