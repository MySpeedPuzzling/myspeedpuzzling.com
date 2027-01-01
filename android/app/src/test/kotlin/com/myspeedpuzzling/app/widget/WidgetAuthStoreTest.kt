package com.myspeedpuzzling.app.widget

import android.content.SharedPreferences
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * A fetch of me_v1.json takes seconds; a page may switch the account or sign out meanwhile. What the late fetch brings
 * back is stored, or its 401 forgets, only while its token is still the stored one (docs/features/mobile-apps/widget.md)
 */
class WidgetAuthStoreTest {
    private val prefs = MemoryPreferences()
    private val store = WidgetAuthStore(prefs)

    @Test
    fun aFetchOfTheStoredTokenIsStored() {
        store.accept("token-a", "account-a")
        assertTrue(store.savePersonalIfToken("token-a", """{"v":1}""", 1000L))
        assertEquals("""{"v":1}""", store.personalJson())
        assertEquals(1000L, store.personalFetchedAt())
    }

    @Test
    fun aLateFetchOfAccountANeverLandsAfterTheSwitchToB() {
        store.accept("token-a", "account-a")
        // the worker started with token-a; the page switches to account B before the answer arrives
        store.accept("token-b", "account-b")
        assertFalse(store.savePersonalIfToken("token-a", """{"player":"A"}""", 1000L))
        assertNull(store.personalJson())
        assertEquals("token-b", store.token())
    }

    @Test
    fun aLateFetchAfterASignOutStoresNothing() {
        store.accept("token-a", "account-a")
        store.accept(null, null)
        assertFalse(store.savePersonalIfToken("token-a", """{"player":"A"}""", 1000L))
        assertNull(store.personalJson())
        assertNull(store.token())
    }

    @Test
    fun aRefusalOfAnOldTokenNeverWipesTheFreshOne() {
        store.accept("token-old", "account-a")
        store.accept("token-new", "account-a")
        store.savePersonalIfToken("token-new", """{"v":1}""", 1000L)
        assertFalse(store.forgetIfToken("token-old"))
        assertEquals("token-new", store.token())
        assertEquals("""{"v":1}""", store.personalJson())
    }

    @Test
    fun aRefusalOfTheStoredTokenForgetsTokenAndNumbers() {
        store.accept("token-a", "account-a")
        store.savePersonalIfToken("token-a", """{"v":1}""", 1000L)
        assertTrue(store.forgetIfToken("token-a"))
        assertNull(store.token())
        assertNull(store.account())
        assertNull(store.personalJson())
    }
}

/** SharedPreferences in memory - an interface of the stub android.jar, so it runs on the JVM */
internal class MemoryPreferences : SharedPreferences {
    val values = mutableMapOf<String, Any?>()

    override fun getAll(): MutableMap<String, *> = values.toMutableMap()
    override fun getString(key: String?, defValue: String?): String? = values[key] as String? ?: defValue
    override fun getStringSet(key: String?, defValues: MutableSet<String>?): MutableSet<String>? = defValues
    override fun getInt(key: String?, defValue: Int): Int = values[key] as Int? ?: defValue
    override fun getLong(key: String?, defValue: Long): Long = values[key] as Long? ?: defValue
    override fun getFloat(key: String?, defValue: Float): Float = values[key] as Float? ?: defValue
    override fun getBoolean(key: String?, defValue: Boolean): Boolean = values[key] as Boolean? ?: defValue
    override fun contains(key: String?): Boolean = values.containsKey(key)
    override fun edit(): SharedPreferences.Editor = Editor()
    override fun registerOnSharedPreferenceChangeListener(listener: SharedPreferences.OnSharedPreferenceChangeListener?) = Unit
    override fun unregisterOnSharedPreferenceChangeListener(listener: SharedPreferences.OnSharedPreferenceChangeListener?) = Unit

    private inner class Editor : SharedPreferences.Editor {
        private val changes = mutableMapOf<String, Any?>()
        private var clear = false

        override fun putString(key: String, value: String?) = apply { changes[key] = value }
        override fun putStringSet(key: String, values: MutableSet<String>?) = apply { changes[key] = values }
        override fun putInt(key: String, value: Int) = apply { changes[key] = value }
        override fun putLong(key: String, value: Long) = apply { changes[key] = value }
        override fun putFloat(key: String, value: Float) = apply { changes[key] = value }
        override fun putBoolean(key: String, value: Boolean) = apply { changes[key] = value }
        override fun remove(key: String) = apply { changes[key] = null }
        override fun clear() = apply { clear = true }
        override fun commit(): Boolean {
            apply()
            return true
        }

        override fun apply() {
            if (clear) values.clear()
            changes.forEach { (key, value) -> if (value == null) values.remove(key) else values[key] = value }
        }
    }
}
