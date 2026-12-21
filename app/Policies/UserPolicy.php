<?php

namespace App\Policies;

/** Only the owner manages users. */
class UserPolicy extends OwnerOnlyPolicy
{
}
