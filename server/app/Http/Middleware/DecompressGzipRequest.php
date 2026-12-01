<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accepts `Content-Encoding: gzip` request bodies (agents compress large check-ins).
 * Inflates in chunks with a hard size cap, so a small "zip bomb" can't exhaust memory.
 */
class DecompressGzipRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        if (strtolower((string) $request->headers->get('Content-Encoding')) !== 'gzip') {
            return $next($request);
        }

        $max = (int) config('lanmon.max_decompressed_bytes');
        $ctx = inflate_init(ZLIB_ENCODING_GZIP);
        $raw = $request->getContent();
        $out = '';
        foreach (str_split($raw, 65536) ?: [] as $chunk) {
            $part = @inflate_add($ctx, $chunk, ZLIB_SYNC_FLUSH);
            if ($part === false) {
                return response()->json(['message' => 'invalid gzip body'], 400);
            }
            $out .= $part;
            if (strlen($out) > $max) {
                return response()->json(['message' => 'decompressed body too large'], 413);
            }
        }
        if ($raw !== '' && inflate_get_status($ctx) !== ZLIB_STREAM_END) {
            return response()->json(['message' => 'truncated gzip body'], 400);
        }

        $request->initialize(
            $request->query->all(), [], $request->attributes->all(), $request->cookies->all(),
            $request->files->all(), $request->server->all(), $out,
        );
        $request->headers->remove('Content-Encoding');
        if ($request->isJson()) {
            $decoded = json_decode($out, true);
            $request->setJson(new InputBag(is_array($decoded) ? $decoded : []));
        }

        return $next($request);
    }
}
