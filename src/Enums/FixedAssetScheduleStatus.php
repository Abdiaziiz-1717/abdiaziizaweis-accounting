<?php

namespace Abdiaziizaweis\Accounting\Enums;

enum FixedAssetScheduleStatus: string
{
    case Pending = 'pending';
    case Posted = 'posted';
    case Skipped = 'skipped';
}
