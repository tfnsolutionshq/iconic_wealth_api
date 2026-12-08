<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AuditLogType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class AuditLog extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'actor_id',
        'action',
        'auditable_type',
        'auditable_id',
        'payload',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    public function resolveType(): string
    {
        $payloadType = $this->payload['type'] ?? null;
        if (is_string($payloadType) && $payloadType !== '') {
            return strtolower($payloadType);
        }

        $action = $this->action;

        if (
            in_array($action, ['member.viewed', 'members.exported', 'user.login', 'user.logout', 'password.changed', 'password.reset'], true)
            || str_starts_with($action, 'auth.')
            || str_starts_with($action, 'notification')
            || str_ends_with($action, '.viewed')
            || str_ends_with($action, '.exported')
        ) {
            return AuditLogType::ACCESS->value;
        }

        if (
            str_starts_with($action, 'savings.')
            || str_starts_with($action, 'wallet.')
            || str_starts_with($action, 'payout_account.')
            || str_starts_with($action, 'interest.')
            || str_starts_with($action, 'savings-settings.')
            || str_starts_with($action, 'savings_settings.')
        ) {
            return AuditLogType::FINANCIAL->value;
        }

        if (
            str_starts_with($action, 'role.')
            || str_starts_with($action, 'roles.')
            || str_starts_with($action, 'staff.role')
            || str_starts_with($action, 'permission')
            || in_array($action, ['staff.created', 'staff.suspended', 'staff.reinstated'], true)
        ) {
            return AuditLogType::ROLES->value;
        }

        if (
            str_starts_with($action, 'member.')
            || str_starts_with($action, 'members.')
        ) {
            return AuditLogType::MEMBERS->value;
        }

        return AuditLogType::ACCESS->value;
    }

    public function resolveTypeLabel(): string
    {
        return match ($this->resolveType()) {
            AuditLogType::FINANCIAL->value => 'Financial',
            AuditLogType::MEMBERS->value => 'Members',
            AuditLogType::ACCESS->value => 'Access',
            AuditLogType::ROLES->value => 'Roles',
            default => ucfirst($this->resolveType()),
        };
    }

    public function resolveActionLabel(): string
    {
        $labels = [
            'member.viewed' => 'Viewed member record',
            'members.exported' => 'Exported members list',
            'member.approved' => 'Approved member record',
            'member.rejected' => 'Rejected member record',
            'member.suspended' => 'Suspended member record',
            'member.invite_resent' => 'Resent login invite',
            'member.password_reset_sent' => 'Sent password reset',
            'member.reinstated' => 'Reinstated member record',
            'staff.suspended' => 'Suspended staff account',
            'staff.reinstated' => 'Reinstated staff account',
            'member.updated' => 'Edited member details',
            'member.edited' => 'Edited member details',
            'staff.role-assigned' => 'Assigned staff role',
            'staff.role_assigned' => 'Assigned staff role',
            'staff.created' => 'Created staff account',
            'password.changed' => 'Changed password',
            'password.reset' => 'Reset password',
            'user.login' => 'User logged in',
            'user.logout' => 'User logged out',
            'notification_settings.updated' => 'Updated notification settings',
            'savings.contribution.recorded' => 'Recorded savings contribution',
            'savings.contribution.confirmed' => 'Confirmed savings contribution',
            'savings.contribution.failed' => 'Savings contribution failed',
            'savings.bank_transfer.initiated' => 'Started bank transfer contribution',
            'savings.bank_transfer.submitted' => 'Marked bank transfer as paid',
            'savings.bank_transfer.cancelled' => 'Cancelled bank transfer contribution',
            'savings.bank_transfer.approved' => 'Approved bank transfer contribution',
            'savings.bank_transfer.rejected' => 'Rejected bank transfer contribution',
            'savings.month.reinstated' => 'Reinstated savings month',
            'savings.bank_transfer.account_updated' => 'Updated company bank account',
            'savings.month.locked' => 'Locked savings month',
            'savings.month.auto-closed' => 'Auto-closed savings month',
            'savings.target.set' => 'Set savings target',
            'savings.target.updated' => 'Updated savings target',
            'savings-settings.change-requested' => 'Requested savings setting change',
            'savings-settings.change-approved' => 'Approved savings setting change',
            'savings-settings.change-rejected' => 'Rejected savings setting change',
            'payout_account.setup' => 'Setup payout bank account',
            'payout_account.change_requested' => 'Requested payout account change',
            'payout_account.change_approved' => 'Approved payout account change',
            'payout_account.change_rejected' => 'Rejected payout account change',
            'wallet.topup.initiated' => 'Initiated wallet funding',
            'wallet.topup.confirmed' => 'Confirmed wallet funding',
            'wallet.topup.failed' => 'Wallet funding failed',
            'wallet.withdrawal.requested' => 'Requested wallet withdrawal',
            'wallet.withdrawal.approved' => 'Approved wallet withdrawal',
            'wallet.withdrawal.rejected' => 'Rejected wallet withdrawal',
            'wallet.withdrawal.cancelled' => 'Cancelled wallet withdrawal',
            'wallet.withdrawal.release_password_failed' => 'Wrong password releasing a withdrawal',
            'wallet.withdrawal.release_code_sent' => 'Sent withdrawal release code',
            'wallet.withdrawal.release_code_failed' => 'Wrong withdrawal release code',
            'wallet.withdrawal.released' => 'Released wallet withdrawal',
            'wallet.withdrawal.outcome_unknown' => 'Withdrawal transfer outcome unknown',
            'wallet.withdrawal.transfer_refused' => 'Withdrawal transfer refused',
            'wallet.withdrawal.transfer_not_found' => 'Withdrawal transfer not found',
            'wallet.withdrawal.paid' => 'Withdrawal paid',
            'wallet.withdrawal.failed' => 'Withdrawal failed and refunded',
            'wallet.withdrawal.reversed' => 'Withdrawal reversed and refunded',
            'wallet.withdrawal.flagged' => 'Withdrawal flagged for attention',
            'wallet.topup.mismatch' => 'Wallet funding amount mismatch',
            'interest.config.created' => 'Created interest config',
            'interest.config.updated' => 'Updated interest config',
            'interest.config.calculated' => 'Calculated interest config',
            'interest.config.submitted' => 'Submitted interest config',
            'interest.config.approved' => 'Approved interest config',
            'interest.config.rejected' => 'Rejected interest config',
            'interest.entry.exception-granted' => 'Granted interest exception',
            'interest.payout.batch-created' => 'Created interest payout batch',
            'interest.payout.disbursed' => 'Credited payout batch to member wallets',
            'interest.payout.credited' => 'Credited payout to member wallet',
            'interest.payout.disbursement-started' => 'Started interest disbursement',
            'interest.payout.retried' => 'Retried interest payout',
            'interest.payout.marked-paid' => 'Marked interest payout paid',
            'interest.payout.failed' => 'Interest payout failed',
        ];

        if (isset($labels[$this->action])) {
            return $labels[$this->action];
        }

        return ucfirst(str_replace(['.', '_', '-'], ' ', $this->action));
    }

    public function resolveRecord(): string
    {
        if (isset($this->payload['record']) && is_string($this->payload['record']) && $this->payload['record'] !== '') {
            return $this->payload['record'];
        }

        if (isset($this->payload['member_id']) && is_string($this->payload['member_id']) && $this->payload['member_id'] !== '') {
            return $this->payload['member_id'];
        }

        if (isset($this->payload['reference']) && is_string($this->payload['reference']) && $this->payload['reference'] !== '') {
            return $this->payload['reference'];
        }

        if ($this->action === 'members.exported') {
            return 'Members';
        }

        $auditable = $this->auditable;
        if ($auditable instanceof User) {
            return $auditable->member_id ?? $auditable->full_name ?? (string) $auditable->getKey();
        }

        if ($auditable !== null) {
            if (isset($auditable->reference)) {
                return (string) $auditable->reference;
            }
            if (isset($auditable->name)) {
                return (string) $auditable->name;
            }
            if (isset($auditable->member_id)) {
                return (string) $auditable->member_id;
            }
        }

        if ($this->auditable_id !== null) {
            return (string) $this->auditable_id;
        }

        return '—';
    }

    public function resolveChange(): string
    {
        if (isset($this->payload['change']) && is_string($this->payload['change']) && $this->payload['change'] !== '') {
            return $this->payload['change'];
        }

        if (isset($this->payload['role']) && isset($this->payload['previous_roles'])) {
            return 'Role changed to ' . ucfirst((string) $this->payload['role']);
        }

        if (isset($this->payload['status'])) {
            return 'Status: ' . (string) $this->payload['status'];
        }

        if (isset($this->payload['rejection_reason'])) {
            return 'Reason: ' . (string) $this->payload['rejection_reason'];
        }

        if (isset($this->payload['suspension_reason'])) {
            return 'Reason: ' . (string) $this->payload['suspension_reason'];
        }

        if (isset($this->payload['changed_fields']) && is_array($this->payload['changed_fields'])) {
            return implode(', ', array_map(fn ($f) => ucfirst(str_replace('_', ' ', (string) $f)), $this->payload['changed_fields']));
        }

        return '—';
    }

    public function formattedWhen(): string
    {
        return $this->created_at?->format('j M, H:i') ?? '—';
    }
}
