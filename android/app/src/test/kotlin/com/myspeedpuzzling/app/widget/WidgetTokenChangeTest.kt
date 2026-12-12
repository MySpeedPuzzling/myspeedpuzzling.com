package com.myspeedpuzzling.app.widget

import org.junit.Assert.assertEquals
import org.junit.Test

class WidgetTokenChangeTest {
    @Test
    fun theSameTokenChangesNothing() {
        assertEquals(WidgetTokenChange.NONE, WidgetTokenChange.of("t1", "acc", "t1", "acc"))
        assertEquals(WidgetTokenChange.NONE, WidgetTokenChange.of(null, null, null, null))
    }

    @Test
    fun aNewTokenOfTheSameAccountKeepsTheNumbers() {
        assertEquals(WidgetTokenChange.REFRESHED, WidgetTokenChange.of("t1", "acc", "t2", "acc"))
    }

    @Test
    fun signingInOrAnotherAccountDropsThePreviousNumbers() {
        assertEquals(WidgetTokenChange.NEW_ACCOUNT, WidgetTokenChange.of(null, null, "t1", "acc"))
        assertEquals(WidgetTokenChange.NEW_ACCOUNT, WidgetTokenChange.of("t1", "acc", "t9", "other"))
    }

    @Test
    fun signingOutDropsTokenAndNumbers() {
        assertEquals(WidgetTokenChange.SIGNED_OUT, WidgetTokenChange.of("t1", "acc", null, null))
        assertEquals(WidgetTokenChange.SIGNED_OUT, WidgetTokenChange.of("t1", "acc", "", ""))
        // A token without the account it belongs to is not trusted either
        assertEquals(WidgetTokenChange.SIGNED_OUT, WidgetTokenChange.of("t1", "acc", "t2", null))
    }
}
