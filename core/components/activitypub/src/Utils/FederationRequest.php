<?php

namespace MatDave\ActivityPub\Utils;

use MODX\Revolution\modRequest;

/**
 * The front-end request of the federation API: modRequest with the
 * request-context behaviors site code relies on neutralized (the
 * mediascanner scanRequest pattern).
 *
 * The API's modX never runs handleRequest(), yet parsed site content runs
 * through the full MODX parser — so site snippets need a request object that
 * answers without exposing the API's own HTTP context: its headers are the
 * federation client's (Accept, Signature, …), not site input.
 */
class FederationRequest extends modRequest
{
    /**
     * Site code gets no header contract here: the API's own headers must not
     * leak into parsed content.
     *
     * The parameter stays untyped like the parent's — a typed override is a
     * fatal LSP error, the covariant return type is not.
     */
    public function getHeaders($ucKeys = false): array
    {
        return [];
    }
}
