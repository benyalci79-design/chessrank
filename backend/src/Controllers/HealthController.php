<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\Response;

final class HealthController
{
    public function show(): never
    {
        try {
            Database::pdo()->query('SELECT 1');
        } catch (\Throwable) {
            Response::json([
                'error' => [
                    'code' => 'DATABASE_UNAVAILABLE',
                    'message' => 'Database is unavailable.',
                ],
            ], 503);
        }

        Response::json([
            'status' => 'ok',
            'database' => 'ok',
        ]);
    }
}
