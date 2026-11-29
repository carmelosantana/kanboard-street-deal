<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Model;

use Kanboard\Model\UserModel;

/** D16. Forfeits a player's open runs in the same call that disables them. */
final class ForfeitingUserModel extends UserModel
{
    public function disable($user_id)
    {
        $result = parent::disable($user_id);
        (new RunModel($this->container))->forfeitUser((int) $user_id);
        return $result;
    }
}
