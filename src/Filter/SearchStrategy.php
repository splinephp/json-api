<?php

declare(strict_types=1);

namespace Spline\JsonApi\Filter;

/**
 * Search strategies for SearchFilter
 *
 * @author    Maarten Thiebou
 * @copyright SplinePhp
 * @license   https://opensource.org/licenses/MIT
 */
enum SearchStrategy: string
{
    case PARTIAL = 'partial';  // LIKE %value% (contains)
    case EXACT = 'exact';      // = value (exact match)
    case START = 'start';      // LIKE value% (starts with)
    case END = 'end';          // LIKE %value (ends with)
}
