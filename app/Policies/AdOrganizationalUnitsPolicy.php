<?php

declare(strict_types=1);

namespace App\Policies;

use Illuminate\Foundation\Auth\User as AuthUser;
use App\Models\AdOrganizationalUnits;
use Illuminate\Auth\Access\HandlesAuthorization;

class AdOrganizationalUnitsPolicy
{
    use HandlesAuthorization;
    
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:AdOrganizationalUnits');
    }

    public function view(AuthUser $authUser, AdOrganizationalUnits $adOrganizationalUnits): bool
    {
        return $authUser->can('View:AdOrganizationalUnits');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:AdOrganizationalUnits');
    }

    public function update(AuthUser $authUser, AdOrganizationalUnits $adOrganizationalUnits): bool
    {
        return $authUser->can('Update:AdOrganizationalUnits');
    }

    public function delete(AuthUser $authUser, AdOrganizationalUnits $adOrganizationalUnits): bool
    {
        return $authUser->can('Delete:AdOrganizationalUnits');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:AdOrganizationalUnits');
    }

}