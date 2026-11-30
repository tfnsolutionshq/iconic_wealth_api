<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListBanksRequest;
use App\Services\PaystackService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;

class BankController extends Controller
{
    use ApiResponse;

    public function index(ListBanksRequest $request, PaystackService $paystack): JsonResponse
    {
        $search = trim((string) $request->validated('search', ''));

        $banks = collect($paystack->listBanks())
            ->when($search !== '', fn ($banks) => $banks->filter(
                fn (array $bank): bool => mb_stripos((string) ($bank['name'] ?? ''), $search) !== false
                    || (string) ($bank['code'] ?? '') === $search
            ))
            ->values();

        $perPage = (int) ($request->validated('per_page') ?? 15);
        $page = (int) ($request->validated('page') ?? 1);

        return $this->successResponse(
            data: $banks->forPage($page, $perPage)->values()->all(),
            message: 'Banks retrieved successfully.',
            meta: [
                'current_page' => $page,
                'per_page' => $perPage,
                'last_page' => max(1, (int) ceil($banks->count() / $perPage)),
                'total' => $banks->count(),
            ]
        );
    }
}
