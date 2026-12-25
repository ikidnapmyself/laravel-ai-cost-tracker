<?php

namespace Ikidnapmyself\AiCostTracker;

enum ModelCallOutcome: string
{
    /** The provider replied and the reply was used. */
    case Accepted = 'accepted';

    /** The provider replied, and billed it, but the reply couldn't be used. */
    case Rejected = 'rejected';

    /** The call failed before a usable reply. */
    case Failed = 'failed';
}
