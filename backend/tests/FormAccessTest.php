<?php

declare(strict_types=1);

namespace Ecf\Tests;

use Ecf\Models\User;
use PHPUnit\Framework\TestCase;

/**
 * Accesso limitato per form (tabella form_user): solo Viewer/Editor con
 * assegnazioni sono limitati; senza assegnazioni nulla cambia.
 */
final class FormAccessTest extends TestCase
{
    private function user(string $role, array $formIds): User
    {
        $u = new User(['role' => $role]);
        $u->setAssignedFormIds($formIds);

        return $u;
    }

    public function testWithoutAssignmentsEveryoneSeesAllForms(): void
    {
        foreach (User::ROLES as $role) {
            $u = $this->user($role, []);
            $this->assertNull($u->restrictedFormIds(), $role);
            $this->assertTrue($u->canAccessForm(99), $role);
        }
    }

    public function testViewerAndEditorAreLimitedToAssignedForms(): void
    {
        foreach ([User::ROLE_VIEWER, User::ROLE_EDITOR] as $role) {
            $u = $this->user($role, ['16', 15, 15]);
            $this->assertSame([15, 16], $u->restrictedFormIds());
            $this->assertTrue($u->canAccessForm(15));
            $this->assertFalse($u->canAccessForm(14));
        }
    }

    public function testAdminsIgnoreAssignments(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN] as $role) {
            $u = $this->user($role, [15]);
            $this->assertNull($u->restrictedFormIds());
            $this->assertTrue($u->canAccessForm(14));
            $this->assertSame([], $u->toPublicArray()['form_ids']);
        }
    }

    public function testRestrictedEditorCanEditButNotCreate(): void
    {
        $limited = $this->user(User::ROLE_EDITOR, [15])->capabilities();
        $this->assertTrue($limited['edit_forms']);
        $this->assertFalse($limited['create_forms']);

        $this->assertTrue($this->user(User::ROLE_EDITOR, [])->capabilities()['create_forms']);
        $this->assertFalse($this->user(User::ROLE_VIEWER, [])->capabilities()['create_forms']);
        $this->assertFalse($this->user(User::ROLE_VIEWER, [15])->capabilities()['edit_forms']);
    }

    public function testPublicArrayExposesAssignments(): void
    {
        $this->assertSame([15, 16], $this->user(User::ROLE_VIEWER, [16, 15])->toPublicArray()['form_ids']);
    }
}
