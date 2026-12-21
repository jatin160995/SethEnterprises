<?php

namespace App\Policies;

use App\Models\User;

/**
 * Every ability allowed for the owner only. (Laravel ignores before() for abilities
 * the policy has no method for, so each one is spelled out.)
 */
abstract class OwnerOnlyPolicy
{
    public function viewAny(User $user): bool { return $user->isOwner(); }
    public function view(User $user): bool { return $user->isOwner(); }
    public function create(User $user): bool { return $user->isOwner(); }
    public function update(User $user): bool { return $user->isOwner(); }
    public function delete(User $user): bool { return $user->isOwner(); }
    public function deleteAny(User $user): bool { return $user->isOwner(); }
    public function replicate(User $user): bool { return $user->isOwner(); }
    public function reorder(User $user): bool { return $user->isOwner(); }
    public function forceDelete(User $user): bool { return false; }
    public function forceDeleteAny(User $user): bool { return false; }
    public function restore(User $user): bool { return false; }
    public function restoreAny(User $user): bool { return false; }
}
