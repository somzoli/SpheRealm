<?php

declare(strict_types=1);

namespace App\Policies;

use Illuminate\Foundation\Auth\User as AuthUser;
use App\Models\AdGroups;
use Illuminate\Auth\Access\HandlesAuthorization;

class AdGroupsPolicy
{
    use HandlesAuthorization;
    
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:AdGroups');
    }

    public function view(AuthUser $authUser, AdGroups $adGroups): bool
    {
        return $authUser->can('View:AdGroups');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:AdGroups');
    }

    public function update(AuthUser $authUser, AdGroups $adGroups): bool
    {
        return $authUser->can('Update:AdGroups');
    }

    public function delete(AuthUser $authUser, AdGroups $adGroups): bool
    {
        return $authUser->can('Delete:AdGroups');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:AdGroups');
    }

}