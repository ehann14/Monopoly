<?php

namespace App\Exceptions;

use Illuminate\Http\Request;
use RuntimeException;

/** Dilempar saat aksi melanggar aturan game. Pesannya aman ditampilkan ke pemain. */
class GameRuleException extends RuntimeException
{
    /**
     * Bila tidak ditangkap controller (mis. aksi Game Master), balas 422 JSON yang rapi
     * alih-alih halaman error 500. Permintaan non-JSON memakai penanganan bawaan Laravel.
     */
    public function render(Request $request): mixed
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $this->getMessage()], 422);
        }

        return false;
    }
}