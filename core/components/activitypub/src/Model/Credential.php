<?php
namespace MatDave\ActivityPub\Model;

/**
 * Class Credential
 *
 * One linked external account per actor and service (e.g. a Mastodon account).
 * The `secret` column is the ciphertext envelope produced by
 * Utils\SecretBox, never a plaintext token; `meta` is the non-secret account
 * summary the managers may display. Nothing here may leak either column onto
 * an actor document or a grid.
 *
 * @property integer $actor
 * @property string $service
 * @property string $secret
 * @property string $meta
 * @property integer|null $verifiedon
 * @property string $createdon
 *
 * @package MatDave\ActivityPub\Model
 */
class Credential extends \xPDO\Om\xPDOSimpleObject
{
}
