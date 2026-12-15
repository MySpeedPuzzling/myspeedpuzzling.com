package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class AppLanguageTest {
    @Test
    fun aChoiceIsSetWithThePhonesRegion() {
        assertEquals("cs-US", AppLanguage.next("cs", null, "US"))
        assertEquals("en-CZ", AppLanguage.next("en", "cs", "CZ"))
        assertEquals("ja", AppLanguage.next("ja", "cs", ""))
    }

    @Test
    fun theSameLanguageChangesNothing() {
        assertNull(AppLanguage.next("cs", "cs", "CZ"))
        assertNull(AppLanguage.next(null, null, "CZ"))
    }

    @Test
    fun neverChosenGoesBackToThePhone() {
        assertEquals("", AppLanguage.next(null, "cs", "CZ"))
    }

    @Test
    fun anUnknownLanguageIsIgnored() {
        assertNull(AppLanguage.next("xx", "cs", "CZ"))
    }
}
