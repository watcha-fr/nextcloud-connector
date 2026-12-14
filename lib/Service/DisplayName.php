<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2026, Watcha <contact@watcha.fr>
 *
 * @license GNU AGPL version 3 or any later version
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 *
 */

namespace OCA\Watcha\Service;

use OCP\IUser;
use OCP\User\Backend\IGetDisplayNameBackend;

/**
 * Le nom à transmettre à Synapse quand on lui déclare un compte.
 *
 * `IUser::getDisplayName()` garde en mémoire la première valeur lue. Quand
 * user_oidc crée un compte à la première connexion, quelque chose lit le nom
 * avant qu'il soit posé : l'objet garde l'identifiant jusqu'à la fin de la
 * requête, alors que user_oidc a déjà enregistré le vrai nom dans sa table.
 * L'adresse arrive juste après, la déclaration part, et Synapse recevait
 * l'identifiant comme nom affiché. On demande donc le nom au backend, qui le
 * relit à chaque appel.
 *
 * Un nom égal à l'identifiant n'en est pas un : on n'envoie rien, et Synapse
 * affiche l'adresse.
 */
class DisplayName {

    public static function of(IUser $user): ?string {
        $uid = $user->getUID();

        $name = "";
        $backend = $user->getBackend();
        if ($backend instanceof IGetDisplayNameBackend) {
            $name = trim((string)$backend->getDisplayName($uid));
        }
        if ($name === "" || $name === $uid) {
            $name = trim($user->getDisplayName());
        }

        return $name === "" || $name === $uid ? null : $name;
    }
}
