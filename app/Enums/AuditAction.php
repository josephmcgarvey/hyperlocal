<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * The security-sensitive verbs BUILD_PLAN.md requires an audit trail for, plus
 * the generic model verbs emitted by the Auditable observer.
 */
enum AuditAction: string implements HasColor, HasLabel
{
    case UserLoggedIn = 'user.logged_in';
    case UserLoginFailed = 'user.login_failed';
    case UserLoggedOut = 'user.logged_out';

    case EnrollmentTokenCreated = 'enrollment_token.created';
    case EnrollmentTokenUsed = 'enrollment_token.used';
    case EnrollmentTokenRevoked = 'enrollment_token.revoked';
    case EnrollmentClaimRejected = 'enrollment_token.claim_rejected';

    case DeviceEnrolled = 'device.enrolled';
    case DeviceApproved = 'device.approved';
    case DeviceSuspended = 'device.suspended';
    case DeviceRevoked = 'device.revoked';
    case DeviceCredentialRotated = 'device.credential_rotated';
    case DeviceKeyRotated = 'device.key_rotated';
    case DeviceLoggedOut = 'device.logged_out';

    case AclRuleCreated = 'acl_rule.created';
    case AclRuleUpdated = 'acl_rule.updated';
    case AclRuleDeleted = 'acl_rule.deleted';

    case NetworkCreated = 'network.created';
    case NetworkUpdated = 'network.updated';
    case NetworkDeleted = 'network.deleted';

    case SettingChanged = 'setting.changed';

    case RecordCreated = 'record.created';
    case RecordUpdated = 'record.updated';
    case RecordDeleted = 'record.deleted';

    public function getLabel(): string
    {
        return ucfirst(str_replace(['.', '_'], [': ', ' '], $this->value));
    }

    public function getColor(): string
    {
        return match (true) {
            in_array($this, [
                self::UserLoginFailed,
                self::DeviceRevoked,
                self::EnrollmentTokenRevoked,
                self::EnrollmentClaimRejected,
                self::AclRuleDeleted,
                self::NetworkDeleted,
                self::RecordDeleted,
            ], true) => 'danger',

            in_array($this, [
                self::DeviceApproved,
                self::DeviceEnrolled,
                self::EnrollmentTokenCreated,
            ], true) => 'success',

            default => 'gray',
        };
    }
}
