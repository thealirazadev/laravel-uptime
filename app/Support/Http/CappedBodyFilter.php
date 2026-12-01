<?php

namespace App\Support\Http;

use php_user_filter;

/**
 * Write filter behind CappedBody. It reports every incoming byte as consumed,
 * so fwrite() (and therefore cURL's write callback) always sees a full write and
 * the transfer continues, but it passes on only the bytes CappedBody accepts.
 *
 * @internal
 */
class CappedBodyFilter extends php_user_filter
{
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        /** @var CappedBody $body */
        $body = $this->params;

        while ($bucket = stream_bucket_make_writeable($in)) {
            $consumed += $bucket->datalen;

            $kept = $body->accept($bucket->data);

            if ($kept === '') {
                continue;
            }

            $bucket->data = $kept;
            stream_bucket_append($out, $bucket);
        }

        return PSFS_PASS_ON;
    }
}
