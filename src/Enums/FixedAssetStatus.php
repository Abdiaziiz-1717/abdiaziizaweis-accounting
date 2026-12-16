<?php

namespace Abdiaziizaweis\Accounting\Enums;

enum FixedAssetStatus: string
{
    case Active = 'active';
    case FullyDepreciated = 'fully_depreciated';
    case Disposed = 'disposed';
}
