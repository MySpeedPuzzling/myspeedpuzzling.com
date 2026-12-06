package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Test

class ShownAgainTest {
    @Test
    fun theEventAndTheComponentAreThoseThePageListensFor() {
        // assets/native_page_refresh.js SHOWN_AGAIN_EVENT / SHOWN_AGAIN_COMPONENT (NativeContractTest checks the web side)
        assertEquals("msp:shown-again", ShownAgain.EVENT)
        assertEquals("shown-again", ShownAgainCapability.NAME)
    }

    @Test
    fun theScriptDispatchesTheEventOnTheDocument() {
        assertEquals("document.dispatchEvent(new Event('msp:shown-again'))", ShownAgain.SCRIPT)
    }
}
