<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Pagination;

/** Why a cursor is refused. The values are the codes of the issue, the same in every server. */
enum CursorError: string
{
    /** Changed, or made for another list or tenant, or not by this server. */
    case Invalid = 'invalid_cursor';

    /** Made for this list with other filters. */
    case FiltersChanged = 'cursor_filters_changed';

    public function message(): string
    {
        return match ($this) {
            self::Invalid => 'The cursor is not valid.',
            self::FiltersChanged => 'The filters changed. Start again without a cursor.',
        };
    }
}
