<?php

declare(strict_types=1);

namespace Sync\Http;

use JsonException;
use PDOException;
use Sync\Db\Connection;
use Sync\Import\ImportException;
use Sync\Import\Importer;
use Sync\Import\SchemaMissingException;
use Throwable;

final class Application
{
    private const PAGE_SIZE = 50;
    private const REASONS = [
        'ok',
        'missing_field',
        'invalid_email',
        'bad_date',
        'ends_before_start',
        'role_conflict_in_file',
        'duplicate_in_file',
        'stale_source',
    ];

    public function run(): void
    {
        try {
            $this->dispatch();
        } catch (HttpException $e) {
            $this->sendJson(['error' => $e->getMessage()], $e->status);
        } catch (ImportException $e) {
            $this->sendJson(['error' => $e->getMessage()], 422);
        } catch (SchemaMissingException $e) {
            $this->sendJson(['error' => $e->getMessage()], 500);
        } catch (PDOException $e) {
            error_log($e->__toString());
            $this->sendJson(['error' => 'Database operation failed.'], 500);
        } catch (Throwable $e) {
            error_log($e->__toString());
            $this->sendJson(['error' => 'Internal server error.'], 500);
        }
    }

    private function dispatch(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

        if ($method === 'POST' && $path === '/preview') {
            $this->preview();
            return;
        }
        if ($method === 'POST' && $path === '/apply') {
            $this->apply();
            return;
        }
        if ($path === '/preview' || $path === '/apply') {
            throw new HttpException(405, 'Method not allowed.');
        }
        if (preg_match('#^/preview/([a-f0-9]{32})/rows$#', $path, $matches)) {
            if ($method !== 'GET') {
                throw new HttpException(405, 'Method not allowed.');
            }
            $this->listRows($matches[1]);
            return;
        }
        if (preg_match('#^/preview/([a-f0-9]{32})/rejects\.csv$#', $path, $matches)) {
            if ($method !== 'GET') {
                throw new HttpException(405, 'Method not allowed.');
            }
            $this->downloadRejects($matches[1]);
            return;
        }
        throw new HttpException(404, 'Endpoint not found.');
    }

    private function preview(): void
    {
        $upload = $_FILES['file'] ?? null;
        if (
            !is_array($upload)
            || !isset($upload['error'], $upload['tmp_name'])
            || !is_string($upload['tmp_name'])
        ) {
            throw new HttpException(400, 'Upload a CSV file using the "file" field.');
        }
        if ($upload['error'] !== UPLOAD_ERR_OK) {
            $status = $upload['error'] === UPLOAD_ERR_INI_SIZE || $upload['error'] === UPLOAD_ERR_FORM_SIZE ? 413 : 400;
            throw new HttpException($status, 'The CSV upload failed (upload error ' . $upload['error'] . ').');
        }

        $store = new PreviewStore();
        $id = $store->newId();
        $store->saveUpload((string) $upload['tmp_name'], $id);
        $writer = fopen($store->rowsPath($id), 'xb');
        if ($writer === false) {
            if (is_file($store->uploadPath($id)) && !unlink($store->uploadPath($id))) {
                error_log('Unable to remove upload after preview storage failure.');
            }
            throw new HttpException(500, 'Unable to create preview storage.');
        }

        $counts = [];
        $total = 0;
        try {
            foreach ((new Importer(Connection::fromEnv()))->run($store->uploadPath($id), false) as $row) {
                $counts[$row['action']] = ($counts[$row['action']] ?? 0) + 1;
                $json = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $record = $json . "\n";
                $written = 0;
                while ($written < strlen($record)) {
                    $bytes = fwrite($writer, substr($record, $written));
                    if ($bytes === false || $bytes === 0) {
                        throw new HttpException(500, 'Unable to write preview results.');
                    }
                    $written += $bytes;
                }
                $total++;
            }
        } catch (Throwable $e) {
            fclose($writer);
            foreach ([$store->uploadPath($id), $store->rowsPath($id)] as $path) {
                if (is_file($path) && !unlink($path)) {
                    error_log('Unable to remove incomplete preview file: ' . $path);
                }
            }
            throw $e;
        }
        fclose($writer);

        $this->sendJson([
            'preview_id' => $id,
            'summary' => ['total' => $total, 'counts' => $counts],
        ], 201);
    }

    private function listRows(string $id): void
    {
        $store = new PreviewStore();
        $this->requirePreview($store, $id);
        $pageValue = (string) ($_GET['page'] ?? '1');
        if (!preg_match('/^[1-9]\d*$/', $pageValue)) {
            throw new HttpException(400, 'page must be a positive integer.');
        }
        $page = (int) $pageValue;
        $action = $this->filter('action');
        $reason = $this->filter('reason');
        $offset = ($page - 1) * self::PAGE_SIZE;
        $total = 0;
        $rows = [];

        foreach ($store->rows($id) as $row) {
            if (($action !== '' && $row['action'] !== $action) || ($reason !== '' && $row['reason'] !== $reason)) {
                continue;
            }
            if ($total >= $offset && count($rows) < self::PAGE_SIZE) {
                $rows[] = $row;
            }
            $total++;
        }

        $this->sendJson([
            'page' => $page,
            'page_size' => self::PAGE_SIZE,
            'total' => $total,
            'rows' => $rows,
        ]);
    }

    private function apply(): void
    {
        try {
            $payload = json_decode((string) file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new HttpException(400, 'Request body must be valid JSON.');
        }
        $id = is_array($payload) ? ($payload['preview_id'] ?? null) : null;
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/', $id)) {
            throw new HttpException(400, 'preview_id is required.');
        }

        $store = new PreviewStore();
        $this->requirePreview($store, $id);
        $counts = [];
        $total = 0;
        foreach ((new Importer(Connection::fromEnv()))->run($store->uploadPath($id), true) as $row) {
            $counts[$row['action']] = ($counts[$row['action']] ?? 0) + 1;
            $total++;
        }
        $this->sendJson(['result' => ['total' => $total, 'counts' => $counts]]);
    }

    private function downloadRejects(string $id): void
    {
        $store = new PreviewStore();
        $this->requirePreview($store, $id);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="rejects.csv"');
        header('X-Content-Type-Options: nosniff');
        $output = fopen('php://output', 'wb');
        if ($output === false) {
            throw new HttpException(500, 'Unable to generate rejects CSV.');
        }
        fputcsv($output, ['line', 'reason', 'raw_row'], ',', '"', '');
        foreach ($store->rows($id) as $row) {
            if (in_array($row['action'], ['skip', 'conflict'], true)) {
                fputcsv(
                    $output,
                    [$row['line'], $row['reason'], json_encode($row['raw'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
                    ',',
                    '"',
                    ''
                );
            }
        }
        fclose($output);
    }

    private function requirePreview(PreviewStore $store, string $id): void
    {
        if (!$store->hasUpload($id) || !is_file($store->rowsPath($id))) {
            throw new HttpException(404, 'Preview not found.');
        }
    }

    private function filter(string $key): string
    {
        $value = $_GET[$key] ?? '';
        if (!is_string($value)) {
            throw new HttpException(400, "$key must be a string.");
        }
        if ($key === 'reason' && $value !== '' && !in_array($value, self::REASONS, true)) {
            throw new HttpException(400, 'Unsupported reason filter.');
        }
        return $value;
    }

    /** @param array<string,mixed> $payload */
    private function sendJson(array $payload, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
