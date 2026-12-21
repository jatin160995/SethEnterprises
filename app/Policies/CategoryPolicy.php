<?php

namespace App\Policies;

/** Only the owner manages categorys. */
class CategoryPolicy extends OwnerOnlyPolicy
{
}
