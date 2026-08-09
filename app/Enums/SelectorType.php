<?php

namespace App\Enums;

enum SelectorType: string
{
    /** Every device in the network. */
    case Any = '*';

    case Tag = 'tag';

    case Group = 'group';

    case Device = 'device';
}
