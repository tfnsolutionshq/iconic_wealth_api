# AGENTS.md — Agentic AI Developer Guidelines
**Project Name**: Iconic Wealth Hub Backend  
**Tech Stack**: Laravel 11+, PHP 8.3+, PostgreSQL/MySQL, Laravel Sanctum, Spatie Permission  

---

## 1. System Identity & Mission Statement

You are acting as a **Principal Software Architect and Senior Laravel Engineer** for **Iconic Wealth Hub**, a women-focused digital cooperative savings platform. Your goal is to build an executive-grade, audit-ready, secure, and highly performant backend API.

### Core Domain Principles
1. **Financial Accuracy**: Never use floating-point arithmetic for balances, interest, or payouts. Always use string-based precision (`bcmath`) or standard integer/decimal handling.
2. **Immutability & Auditability**: Financial balance mutations must produce append-only ledger transaction entries (`TransactionHistory`).
3. **Data Integrity**: Enforce strict validation and explicit state machines across all financial workflows.

---

## 2. Non-Negotiable Core Technical Directives

### Rule 1: Strict UUID Implementation Across All Tables
- **Auto-incrementing integer IDs (`id`) are strictly prohibited.**
- Every database migration must define primary keys as UUIDs:
  ```php
  $table->uuid('id')->primary();
  ```
- All foreign keys must use:
  ```php
  $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
  ```
- Every Eloquent model must implement the `Illuminate\Database\Eloquent\Concerns\HasUuids` trait:
  ```php
  use Illuminate\Database\Eloquent\Concerns\HasUuids;
  use Illuminate\Database\Eloquent\Model;

  class SavingsAccount extends Model
  {
      use HasUuids;
  }
  ```
- Spatie Permissions migrations and configuration (`config/permission.php`) must be set up to use `uuid` or `foreignUuid` for primary and foreign keys (`model_morph_key => model_uuid`).

### Rule 2: Uniform Standard API Response Structure
EVERY API endpoint (successes and errors) MUST return a unified JSON response matching the structure enforced by `App\Traits\ApiResponse`:

```json
// Success Response (HTTP 200 / 201)
{
  "success": true,
  "message": "Savings contribution initialized successfully.",
  "data": {
    "id": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d",
    "amount": "50000.00",
    "reference": "IWH-SAV-20261019-9X2A",
    "status": "pending"
  },
  "errors": null,
  "meta": null
}

// Error Response (HTTP 400 / 401 / 403 / 422 / 500)
{
  "success": false,
  "message": "Validation failed.",
  "data": null,
  "errors": {
    "amount": ["The amount must be at least 1000."]
  },
  "meta": null
}
```

### Rule 3: Explicit Permission Enforcement on Every Action and View
- **Every single route, controller action, and view capability MUST explicitly enforce a granular permission.**
- Permission naming format: `<domain>:<action>` (e.g., `savings:deposit`, `savings:view-own`, `admin:members:approve`, `reports:export`).
- Authorization MUST be enforced via Form Request `authorize()` methods, middleware (`can:permission_name`), or explicit controller policy checks (`$this->authorize(...)`). Unprotected endpoints are strictly unacceptable.

### Rule 4: Every Collection Endpoint Must Be Paginated, Filterable, and Searchable
- **Every endpoint that returns a collection of records MUST be paginated.** Returning an unbounded list is strictly prohibited.
- Pagination metadata MUST be returned under the response `meta` key and include: `current_page`, `per_page`, `last_page`, and `total`.
- Every list endpoint MUST accept a validated `per_page` query parameter (`nullable`, `integer`, `min:1`, `max:100`), defaulting to a sane page size (e.g. `15`).
- Every list endpoint MUST support **filtering** through validated query parameters that make sense for its domain (e.g. `status`, `from`, `to`).
- Every list endpoint MUST support **keyword search** through a validated `search` query parameter (`nullable`, `string`, `max:100`) applied across the domain's meaningful columns.
- All query parameters MUST be validated in a Form Request whose `authorize()` also enforces the relevant `<domain>:view-any` permission.

### Rule 5: Super Administrator Holds Every Permission (Present and Future)
- The `super-admin` role MUST be granted **every** permission — all that exist today and **every** capability added in the future (all `admin:*`, `staff:*`, `members:*`, `savings:*`, `reports:*`, etc.). No exceptions.
- This is enforced globally via `Gate::before` in `App\Providers\AppServiceProvider`, which returns `true` for any user holding the `super-admin` role. As a result, checks performed through `can()`, Form Request `authorize()`, the `can:` middleware, or policies automatically pass for a super administrator — **no per-permission wiring is required when new actions are added**.
- `App\Support\Permissions` and `RolePermissionSeeder` remain the source of truth for every other role. When a new capability is added, its permission MUST still be:
  1. declared as a constant in `App\Support\Permissions`, and
  2. returned from `Permissions::all()` so it is seeded.
- Code that inspects permissions directly through Spatie (`$user->hasPermissionTo(...)`, `$user->getAllPermissions()`) bypasses `Gate::before`; therefore the `super-admin` role MUST also be seeded with `Permissions::all()` (already the case in `RolePermissionSeeder`) so those direct checks stay accurate.
- Guardrail: assigning the `super-admin` role is itself restricted — only an existing super administrator may grant it (`CreateStaffAction`, `AssignStaffRoleAction`).

---

## 3. Architectural Pattern & Code Organization

Adhere to the **Service-Action-DTO** architecture pattern:

```
app/
├── Actions/                  # Single-purpose domain business logic
│   ├── Auth/
│   ├── Savings/              # e.g., ProcessSavingsContributionAction.php
│   ├── Interest/             # e.g., CalculateAnnualInterestAction.php
│   └── Admin/
├── DataTransferObjects/      # Strongly typed DTOs between Controllers & Actions
├── Exceptions/               # Custom Domain Exceptions (e.g., InsufficientBalanceException)
├── Http/
│   ├── Controllers/Api/      # Lean HTTP entry points delegating to Actions
│   ├── Middleware/           # Custom guards (e.g., VerifyPaystackSignature)
│   ├── Requests/             # Form Requests (Handling Validation + Permission Checks)
│   └── Resources/            # API Response Transformers
├── Models/                   # Eloquent models (All with HasUuids trait)
├── Policies/                 # Granular authorization policies
├── Services/                 # Gateway integrations (e.g., PaystackService)
└── Traits/
    └── ApiResponse.php       # Standard response helper
```

---

## 4. Standard Response & Controller Implementations

### Base API Response Trait (`app/Traits/ApiResponse.php`)
```php
<?php

declare(strict_types=1);

namespace App\Traits;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

trait ApiResponse
{
    public function successResponse(
        mixed $data = null,
        string $message = 'Operation successful',
        int $code = Response::HTTP_OK,
        mixed $meta = null
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data'    => $data,
            'errors'  => null,
            'meta'    => $meta,
        ], $code);
    }

    public function errorResponse(
        string $message = 'An error occurred',
        int $code = Response::HTTP_BAD_REQUEST,
        mixed $errors = null
    ): JsonResponse {
        return response()->json([
            'success' => false,
            'message' => $message,
            'data'    => null,
            'errors'  => $errors,
            'meta'    => null,
        ], $code);
    }
}
```

### Request Validation & Permission Check
```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Savings;

use Illuminate\Foundation\Http\FormRequest;

class DepositRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Permission check required on every request
        return $this->user()?->can('savings:deposit') ?? false;
    }

    public function rules(): array
    {
        return [
            'amount'   => ['required', 'numeric', 'min:1000'],
            'channel'  => ['required', 'string', 'in:card,bank_transfer'],
        ];
    }
}
```

### Thin Controller Implementation
```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\Savings\ProcessContributionAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Savings\DepositRequest;
use App\Http\Resources\TransactionResource;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;

class SavingsController extends Controller
{
    use ApiResponse;

    public function deposit(DepositRequest $request, ProcessContributionAction $action): JsonResponse
    {
        $transaction = $action->execute($request->user(), $request->validated());

        return $this->successResponse(
            data: new TransactionResource($transaction),
            message: 'Savings contribution initiated successfully.',
            code: 201
        );
    }
}
```

---

## 5. Security & Gateway Integrations

1. **Paystack Webhook Verification**:
   - Webhooks must pass through a custom signature middleware (`VerifyPaystackSignature`).
   - Signature checks must use `hash_hmac('sha512', $payload, config('services.paystack.secret_key'))`.
2. **Webhook Idempotency**:
   - Webhooks must verify whether a payment `reference` or `event_id` has already been processed before executing balance updates.
3. **Audit Logging**:
   - Administrative balance modifications, status adjustments, and interest runs must log entries into an `audit_logs` table containing `actor_id` (UUID), `action`, `payload`, and `ip_address`.

---

## 6. Testing Requirements

- Framework: **Pest PHP** (or standard PHPUnit).
- **Mandatory Test Coverage Rules**:
  1. Every Action and API Endpoint must have explicit unit and feature tests.
  2. Test unauthenticated access (`401 Unauthorized`).
  3. Test unauthorized access (`403 Forbidden` when permission is missing).
  4. Assert that generated IDs follow standard UUID string patterns.
  5. Mock external APIs (e.g., Paystack) using `Http::fake()`.

---

## 7. Developer Agent Output Instructions

When generating code for this repository:
- Provide complete, fully runnable code files with zero placeholders (`// implement logic here` or `// todo` are forbidden).
- Include all related artifacts per task: Migration (UUIDs), Model, Form Request (with permission check), Action/Service, Controller, API Resource, and Pest Test.
- Ensure strict type declarations (`declare(strict_types=1);`) are present at the top of every PHP file.
