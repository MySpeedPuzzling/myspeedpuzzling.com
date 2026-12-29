package com.myspeedpuzzling.app.widget

import org.junit.Assert.assertEquals
import org.junit.Test

/** The website's rule for numbers (tests/Value/PlainNumberTest.php). The iPhone's PlainNumberTests has the same rows */
class PlainNumberTest {
    @Test
    fun neverACommaBetweenTheThousands() {
        assertEquals("0", number(0))
        assertEquals("1000", number(1_000))
        assertEquals("18380", number(18_380))
        assertEquals("99999", number(99_999))
        assertEquals("100\u00A0000", number(100_000))
        assertEquals("610\u00A0000", number(610_000))
        assertEquals("1\u00A0234\u00A0567", number(1_234_567))
        assertEquals("-1000", number(-1_000))
        assertEquals("-100\u00A0000", number(-100_000))
    }
}
