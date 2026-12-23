<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Model\Mute;
use MatDave\ActivityPub\Model\Status;
use MODX\Revolution\modX;

final class InboundModeration
{
    private ?bool $ready = null;
    private array $owners = [];
    private array $mutes = [];
    private TargetResolver $resolver;
    private array $terms;

    public function __construct(private modX $modx)
    {
        $this->resolver = new TargetResolver($modx);
        $terms = (string)$modx->getOption('activitypub.blocked_terms', null, '');
        $this->terms = array_values(array_filter(array_map('trim', preg_split('/[,\r\n]+/', $terms)), 'strlen'));
    }

    public function isReady(): bool
    {
        if ($this->ready !== null) {
            return $this->ready;
        }
        $this->ready = false;
        try {
            if (!$this->modx->pdo) {
                $this->modx->connect();
            }
            $inbound = $this->modx->getTableName(Inbound::class);
            $mute = $this->modx->getTableName(Mute::class);
            if ($this->modx->pdo && $inbound && $mute
                && $this->modx->pdo->query("SELECT `approved` FROM {$inbound} LIMIT 0")
                && $this->modx->pdo->query("SELECT `actor`, `remote` FROM {$mute} LIMIT 0")) {
                return $this->ready = true;
            }
        } catch (\Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: inbound moderation schema unavailable: ' . $e->getMessage());
            return false;
        }
        $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: inbound moderation schema unavailable; install the inbound approval column and mute table.');
        return false;
    }

    public function requiresApproval(string $type): bool
    {
        return $type === 'Create' && filter_var($this->modx->getOption('activitypub.inbound_require_approval', null, false), FILTER_VALIDATE_BOOLEAN);
    }

    public function unlinkedQuery(array $types)
    {
        $query = $this->modx->newQuery(Inbound::class);
        $query->where([
            'type:IN' => $types,
            ['resource' => null, 'OR:resource:=' => 0],
            ['status' => null, 'OR:status:=' => 0],
        ]);
        return $query;
    }

    /** @return array{actor:int,resource:int,status:int}|null */
    public function target(Inbound $inbound): ?array
    {
        $resource = (int)$inbound->get('resource');
        $status = (int)$inbound->get('status');
        if ($resource <= 0 && $status <= 0) {
            $uri = (string)$inbound->get('target');
            $resolved = $uri !== '' ? $this->resolver->resolve($uri) : null;
            if ($resolved === null && (string)$inbound->get('type') === 'Create') {
                $payload = json_decode((string)$inbound->get('payload'), true);
                $parent = $payload['object']['inReplyTo'] ?? null;
                if (is_array($parent)) {
                    $parent = $parent['id'] ?? null;
                }
                $resolved = is_string($parent) ? $this->resolver->resolve($parent) : null;
            }
            if ($resolved === null) {
                return null;
            }
            $resource = (int)$resolved['activity']->get('resource');
            $status = (int)$resolved['activity']->get('status');
        }
        $actor = $this->ownerId($resource, $status);
        return $actor > 0 ? ['actor' => $actor, 'resource' => $resource, 'status' => $status] : null;
    }

    public function ownerId(int $resource, int $status): int
    {
        $key = $resource . ':' . $status;
        if (array_key_exists($key, $this->owners)) {
            return $this->owners[$key];
        }
        $actorId = 0;
        try {
            if ($status > 0) {
                $row = $this->modx->getObject(Status::class, ['id' => $status]);
                $actorId = $row instanceof Status ? (int)$row->get('actor') : 0;
            } elseif ($resource > 0) {
                $oldest = null;
                foreach ($this->modx->getIterator(Activity::class, ['resource' => $resource, 'action' => ActivityBuilder::ACTION_CREATE]) as $row) {
                    if ($row instanceof Activity && ($oldest === null || [(int)$row->get('createdon'), (int)$row->get('id')] < [(int)$oldest->get('createdon'), (int)$oldest->get('id')])) {
                        $oldest = $row;
                    }
                }
                $actorId = $oldest === null ? 0 : (int)$oldest->get('actor');
            }
        } catch (\Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to resolve inbound owner: ' . $e->getMessage());
            $actorId = 0;
        }
        return $this->owners[$key] = $actorId;
    }

    public function matches(Inbound $inbound, int $resource, int $status): bool
    {
        $target = $this->target($inbound);
        return $target !== null && ($status > 0
            ? $target['status'] === $status
            : $resource > 0 && $target['resource'] === $resource && $target['status'] === 0);
    }

    public function preloadOwners(array $resources, array $statuses): void
    {
        $resourceIds = array_values(array_unique(array_filter(array_map('intval', $resources))));
        $statusIds = array_values(array_unique(array_filter(array_map('intval', $statuses))));
        $oldest = [];
        foreach ($resourceIds as $id) {
            $this->owners[$id . ':0'] = 0;
        }
        foreach ($statusIds as $id) {
            $this->owners['0:' . $id] = 0;
        }
        try {
            if ($resourceIds !== []) {
                $query = $this->modx->newQuery(Activity::class);
                $query->where(['resource:IN' => $resourceIds, 'action' => ActivityBuilder::ACTION_CREATE]);
                foreach ($this->modx->getIterator(Activity::class, $query) as $row) {
                    $id = (int)$row->get('resource');
                    $order = [(int)$row->get('createdon'), (int)$row->get('id')];
                    if (!isset($oldest[$id]) || $order < $oldest[$id]) {
                        $oldest[$id] = $order;
                        $this->owners[$id . ':0'] = (int)$row->get('actor');
                    }
                }
            }
            if ($statusIds !== []) {
                $query = $this->modx->newQuery(Status::class);
                $query->where(['id:IN' => $statusIds]);
                foreach ($this->modx->getIterator(Status::class, $query) as $row) {
                    $this->owners['0:' . (int)$row->get('id')] = (int)$row->get('actor');
                }
            }
        } catch (\Throwable $e) {
            foreach ($resourceIds as $id) {
                $this->owners[$id . ':0'] = 0;
            }
            foreach ($statusIds as $id) {
                $this->owners['0:' . $id] = 0;
            }
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to resolve inbound owners: ' . $e->getMessage());
        }
    }

    public function visible(Inbound $inbound, ?int $owner = null): bool
    {
        if (!$this->isReady() || (int)$inbound->get('approved') !== 1 || $this->filtered($inbound)) {
            return false;
        }
        $target = $this->target($inbound);
        if ($target === null || ($owner !== null && $target['actor'] !== $owner)) {
            return false;
        }
        $mutes = $this->mutesFor($target['actor']);
        return $mutes !== null && !isset($mutes[(string)$inbound->get('actor')]);
    }

    /**
     * Does moderation hide a reply that did not arrive through the inbox
     * (a reply read from the Mastodon copy of a post)? It is hidden when
     * the post owner muted its author or a blocked term matches its text.
     * Fails closed: an unreadable mute list hides it.
     *
     * @param string[] $authorUris every URI the author is known by
     * @param string[] $texts the HTML or text fields to check for terms
     */
    public function hidesRemote(int $owner, array $authorUris, array $texts): bool
    {
        if ($this->textBlocked($texts)) {
            return true;
        }
        $mutes = $this->mutesFor($owner);
        if ($mutes === null) {
            return true;
        }
        foreach ($authorUris as $uri) {
            if (is_string($uri) && $uri !== '' && isset($mutes[$uri])) {
                return true;
            }
        }
        return false;
    }

    /** @param array<int, mixed> $texts */
    private function textBlocked(array $texts): bool
    {
        if ($this->terms === []) {
            return false;
        }
        foreach ($texts as $value) {
            if (!is_string($value)) {
                continue;
            }
            $text = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            foreach ($this->terms as $term) {
                if (function_exists('mb_stripos') ? mb_stripos($text, $term, 0, 'UTF-8') !== false : stripos($text, $term) !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array<string, true>|null the muted remote URIs of a local actor, null when unreadable */
    private function mutesFor(int $actor): ?array
    {
        if (!$this->isReady()) {
            return null;
        }
        if (!array_key_exists($actor, $this->mutes)) {
            try {
                $table = $this->modx->getTableName(Mute::class);
                $stmt = $this->modx->pdo->prepare("SELECT `remote` FROM {$table} WHERE `actor` = ?");
                if (!$stmt || !$stmt->execute([$actor])) {
                    throw new \RuntimeException('mute query failed');
                }
                $mutes = [];
                while (($remote = $stmt->fetchColumn()) !== false) {
                    $mutes[(string)$remote] = true;
                }
                $code = $stmt->errorCode();
                if ($code !== null && $code !== '00000') {
                    throw new \RuntimeException('mute fetch failed: ' . $code);
                }
                $this->mutes[$actor] = $mutes;
            } catch (\Throwable $e) {
                $this->mutes[$actor] = false;
                $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to read inbound mutes: ' . $e->getMessage());
                return null;
            }
        }
        return is_array($this->mutes[$actor]) ? $this->mutes[$actor] : null;
    }

    private function filtered(Inbound $inbound): bool
    {
        if ($this->terms === [] || (string)$inbound->get('type') !== 'Create') {
            return false;
        }
        $payload = json_decode((string)$inbound->get('payload'), true);
        if (!is_array($payload) || !is_array($payload['object'] ?? null)) {
            return true;
        }
        $object = $payload['object'];
        foreach (['content', 'summary', 'name', 'contentMap', 'summaryMap', 'nameMap'] as $field) {
            $values = $object[$field] ?? [];
            foreach (is_array($values) ? $values : [$values] as $value) {
                if (!is_string($value)) {
                    return true;
                }
                $text = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                foreach ($this->terms as $term) {
                    if (function_exists('mb_stripos') ? mb_stripos($text, $term, 0, 'UTF-8') !== false : stripos($text, $term) !== false) {
                        return true;
                    }
                }
            }
        }
        return false;
    }
}