<?php

declare(strict_types=1);

namespace App\Policies;

use Illuminate\Foundation\Auth\User as AuthUser;
use App\Models\SshKeys;
use Illuminate\Auth\Access\HandlesAuthorization;

class SshKeysPolicy
{
    use HandlesAuthorization;
    
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:SshKeys');
    }

    public function view(AuthUser $authUser, SshKeys $sshKeys): bool
    {
        return $authUser->can('View:SshKeys');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:SshKeys');
    }

    public function update(AuthUser $authUser, SshKeys $sshKeys): bool
    {
        return $authUser->can('Update:SshKeys');
    }

    public function delete(AuthUser $authUser, SshKeys $sshKeys): bool
    {
        return $authUser->can('Delete:SshKeys');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:SshKeys');
    }

}