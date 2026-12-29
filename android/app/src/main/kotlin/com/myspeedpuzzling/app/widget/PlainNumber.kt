package com.myspeedpuzzling.app.widget

import kotlin.math.abs

/**
 * How MySpeedPuzzling writes a number, the website's rule (`src/Value/PlainNumber.php`): never a comma between the thousands. Up to
 * 99999 the digits stand alone ("18380"), from 100000 on a no-break space sets the thousands apart ("610 000"). The iPhone's twin:
 * `PlainNumber.swift`
 */
internal fun number(value: Long): String {
    if (abs(value) < GROUPING_FROM) return value.toString()
    val grouped = abs(value).toString().reversed().chunked(3).joinToString("\u00A0").reversed()
    return if (value < 0) "-$grouped" else grouped
}

private const val GROUPING_FROM = 100_000L
