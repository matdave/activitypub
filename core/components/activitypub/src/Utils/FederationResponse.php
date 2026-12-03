<?php

namespace MatDave\ActivityPub\Utils;

use MODX\Revolution\modResponse;

/**
 * The front-end response of the federation API: modResponse with the
 * page-rendering and redirect behaviors neutralized (the mediascanner
 * scanResponse pattern, deliberately WITHOUT its OnWebPagePrerender and
 * _postProcess shutdown registration — that hook renders and caches MODX
 * pages, and this extra must never write the MODX page cache from the API).
 *
 * Parsed site content runs through the full MODX parser in the API context,
 * so any snippet calling sendRedirect() would otherwise end the API request
 * with a raw Location header and exit(); the page-render paths of
 * outputContent() have no meaning here.
 */
class FederationResponse extends modResponse
{
    /**
     * The API renders its own documents: no content type, no cache write and
     * no served page body from the MODX render pipeline.
     */
    public function outputContent(array $options = [])
    {
        return;
    }

    /**
     * A redirect inside parsed content must never end the API request — the
     * caller still gets its document or JSON response.
     */
    public function sendRedirect($url, $options = false, $type = '', $responseCode = '')
    {
        return;
    }

    /**
     * No manager preview session can be checked in the API context; true
     * keeps every caller on the plain no-preview path.
     */
    public function checkPreview()
    {
        return true;
    }
}
