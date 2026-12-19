<?php

declare(strict_types=1);

namespace App\Policies;

use Illuminate\Foundation\Auth\User as AuthUser;
use App\Models\AdUsers;
use Illuminate\Auth\Access\HandlesAuthorization;

class AdUsersPolicy
{
    use HandlesAuthorization;
    
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:AdUsers');
    }

    public function view(AuthUser $authUser, AdUsers $adUsers): bool
    {
        return $authUser->can('View:AdUsers');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:AdUsers');
    }

    public function update(AuthUser $authUser, AdUsers $adUsers): bool
    {
        return $authUser->can('Update:AdUsers');
    }

    public function delete(AuthUser $authUser, AdUsers $adUsers): bool
    {
        return $authUser->can('Delete:AdUsers');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:AdUsers');
    }

}