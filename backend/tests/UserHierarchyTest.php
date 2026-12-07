<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Models\PasswordToken;
use Ecf\Models\User;
use PHPUnit\Framework\TestCase;

final class UserHierarchyTest extends TestCase
{
    private function makeUser(int $id, string $role, bool $active = true, bool $canViewAuditLogs = false): User
    {
        $u = new User([
            'email' => "{$role}{$id}@edysma.test",
            'name' => ucfirst($role),
            'password_hash' => 'secret-hash',
            'role' => $role,
            'is_active' => $active,
            'can_view_audit_logs' => $canViewAuditLogs,
            'token_version' => 1,
        ]);
        $u->id = $id;

        return $u;
    }

    public function testRoleRankingAndNonEscalation(): void
    {
        $super = $this->makeUser(1, User::ROLE_SUPER_ADMIN);
        $otherSuper = $this->makeUser(2, User::ROLE_SUPER_ADMIN);
        $admin = $this->makeUser(3, User::ROLE_ADMIN);
        $otherAdmin = $this->makeUser(4, User::ROLE_ADMIN);
        $editor = $this->makeUser(5, User::ROLE_EDITOR);
        $viewer = $this->makeUser(6, User::ROLE_VIEWER);

        // Super Admin può gestire chiunque eccetto sé stesso.
        $this->assertFalse($super->canManageUser($super));
        $this->assertTrue($super->canManageUser($otherSuper));
        $this->assertTrue($super->canManageUser($admin));
        $this->assertTrue($super->canManageUser($editor));
        $this->assertTrue($super->canManageUser($viewer));
        $this->assertSame(User::ROLES, $super->assignableRoles());

        // Admin può gestire solo Editor e Viewer (mai sé stesso, altri Admin o Super Admin).
        $this->assertFalse($admin->canManageUser($super));
        $this->assertFalse($admin->canManageUser($admin));
        $this->assertFalse($admin->canManageUser($otherAdmin));
        $this->assertTrue($admin->canManageUser($editor));
        $this->assertTrue($admin->canManageUser($viewer));
        $this->assertSame([User::ROLE_EDITOR, User::ROLE_VIEWER], $admin->assignableRoles());

        // Editor e Viewer non possono gestire nessun utente.
        $this->assertFalse($editor->canManageUser($viewer));
        $this->assertSame([], $editor->assignableRoles());
        $this->assertFalse($viewer->canManageUser($editor));
        $this->assertSame([], $viewer->assignableRoles());
    }

    public function testCapabilitiesMatrixPerRole(): void
    {
        $super = $this->makeUser(1, User::ROLE_SUPER_ADMIN);
        $admin = $this->makeUser(2, User::ROLE_ADMIN);
        $editor = $this->makeUser(3, User::ROLE_EDITOR);
        $viewer = $this->makeUser(4, User::ROLE_VIEWER);

        // Super Admin: tutto true.
        $this->assertTrue($super->hasCapability('manage_api_keys'));
        $this->assertTrue($super->hasCapability('manage_all_api_keys'));
        $this->assertTrue($super->hasCapability('view_audit_logs'));
        $this->assertTrue($super->hasCapability('prune_audit_logs'));
        $this->assertTrue($super->hasCapability('manage_users'));
        $this->assertTrue($super->hasCapability('view_all_submissions'));
        $this->assertTrue($super->hasCapability('delete_submissions'));
        $this->assertTrue($super->hasCapability('publish_forms'));
        $this->assertTrue($super->hasCapability('delete_forms'));
        $this->assertTrue($super->hasCapability('view_secrets'));
        $this->assertContains('audit:read', $super->assignableApiScopes());

        // Admin di default: gestisce le proprie Chiavi API (senza audit:read), ma NON vede i log né le chiavi altrui.
        $this->assertTrue($admin->hasCapability('manage_api_keys'));
        $this->assertFalse($admin->hasCapability('manage_all_api_keys'));
        $this->assertFalse($admin->hasCapability('view_audit_logs'));
        $this->assertFalse($admin->hasCapability('prune_audit_logs'));
        $this->assertNotContains('audit:read', $admin->assignableApiScopes());
        $this->assertContains('forms:read', $admin->assignableApiScopes());
        $this->assertTrue($admin->hasCapability('manage_users'));
        $this->assertTrue($admin->hasCapability('view_all_submissions'));
        $this->assertFalse($admin->hasCapability('delete_submissions'));
        $this->assertTrue($admin->hasCapability('publish_forms'));
        $this->assertTrue($admin->hasCapability('delete_forms'));
        $this->assertTrue($admin->hasCapability('view_secrets'));

        // Admin con delega esplicita Registro attività: vede i log e può assegnare audit:read, ma NON può fare prune.
        $adminWithLogs = $this->makeUser(20, User::ROLE_ADMIN, true, true);
        $this->assertTrue($adminWithLogs->hasCapability('view_audit_logs'));
        $this->assertFalse($adminWithLogs->hasCapability('prune_audit_logs'));
        $this->assertContains('audit:read', $adminWithLogs->assignableApiScopes());

        // Editor: anche se can_view_audit_logs fosse true sul DB, il ruolo non consente mai log o chiavi API.
        $editorWithFlag = $this->makeUser(30, User::ROLE_EDITOR, true, true);
        $this->assertFalse($editorWithFlag->hasCapability('view_audit_logs'));
        $this->assertFalse($editorWithFlag->hasCapability('manage_api_keys'));
        $this->assertSame([], $editorWithFlag->assignableApiScopes());

        // Editor: modifica form, ma non pubblica, non elimina, non vede segreti, non gestisce utenti/API/submission globali.
        $this->assertTrue($editor->hasCapability('edit_forms'));
        $this->assertFalse($editor->hasCapability('view_all_submissions'));
        $this->assertFalse($editor->hasCapability('publish_forms'));
        $this->assertFalse($editor->hasCapability('delete_forms'));
        $this->assertFalse($editor->hasCapability('view_secrets'));
        $this->assertFalse($editor->hasCapability('manage_users'));
        $this->assertFalse($editor->hasCapability('manage_api_keys'));
        $this->assertFalse($editor->hasCapability('view_audit_logs'));
        $this->assertFalse($editor->hasCapability('delete_submissions'));

        // Viewer: sola lettura su form e submission.
        $this->assertTrue($viewer->hasCapability('view_forms'));
        $this->assertTrue($viewer->hasCapability('view_submissions'));
        $this->assertFalse($viewer->hasCapability('view_all_submissions'));
        $this->assertFalse($viewer->hasCapability('edit_forms'));
        $this->assertFalse($viewer->hasCapability('publish_forms'));
        $this->assertFalse($viewer->hasCapability('delete_forms'));
        $this->assertFalse($viewer->hasCapability('view_secrets'));
        $this->assertFalse($viewer->hasCapability('manage_users'));
    }

    public function testPublicSerializationNeverExposesPasswordHash(): void
    {
        $admin = $this->makeUser(10, User::ROLE_ADMIN);
        $data = $admin->toPublicArray(true);

        $this->assertArrayNotHasKey('password_hash', $data);
        $this->assertSame('admin', $data['role']);
        $this->assertSame('Admin', $data['role_label']);
        $this->assertIsArray($data['capabilities']);
        $this->assertSame([User::ROLE_EDITOR, User::ROLE_VIEWER], $data['assignable_roles']);
    }

    public function testPasswordTokenLifecycle(): void
    {
        $gen = PasswordToken::generate();
        $this->assertSame(64, strlen($gen['plain']));
        $this->assertSame(64, strlen($gen['hash']));
        $this->assertSame($gen['hash'], PasswordToken::hashToken($gen['plain']));

        $valid = new PasswordToken([
            'token_hash' => $gen['hash'],
            'purpose' => PasswordToken::PURPOSE_INVITE,
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
        ]);
        $this->assertTrue($valid->isValid());

        $expired = new PasswordToken([
            'token_hash' => $gen['hash'],
            'purpose' => PasswordToken::PURPOSE_RESET,
            'expires_at' => '2020-01-01 00:00:00',
        ]);
        $this->assertFalse($expired->isValid());

        $used = new PasswordToken([
            'token_hash' => $gen['hash'],
            'purpose' => PasswordToken::PURPOSE_RESET,
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            'used_at' => date('Y-m-d H:i:s'),
        ]);
        $this->assertFalse($used->isValid());
    }
}
