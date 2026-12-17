package com.myspeedpuzzling.app

import java.io.File
import java.util.Base64
import org.json.JSONObject
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder

/** share-studio.md "What the shell accepts" - iOS PictureInboxTests.swift */
class PictureInboxTest {
    @get:Rule
    val cache = TemporaryFolder()

    private val jpeg = byteArrayOf(0xFF.toByte(), 0xD8.toByte(), 0xFF.toByte(), 1, 2, 3, 4, 5, 6)
    private val png = byteArrayOf(0x89.toByte(), 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A, 9)
    private var time = 1_000_000_000L
    private fun inbox(readable: Boolean = true) = PictureInbox(cache.root, { time }) { _, _ -> readable }

    private fun part(bytes: ByteArray = jpeg, batch: String = "b", index: Int = 0, count: Int = 1, type: String = "image/jpeg", part: Int = 0, parts: Int = 1) =
        PictureInbox.Part(batch, index, count, type, part, parts, Base64.getEncoder().encodeToString(bytes))

    private fun folders() = PictureInbox.root(cache.root).list()?.size ?: 0

    @Test
    fun partsBecomeThePicturesInTheirOrderUnderOurOwnNames() {
        val inbox = inbox()
        assertTrue(inbox.receive(part(jpeg.copyOfRange(0, 3), "../../evil", 0, 2, part = 0, parts = 2)))
        assertNull("not whole yet", inbox.pictures("../../evil"))
        assertTrue(inbox.receive(part(jpeg.copyOfRange(3, 9), "../../evil", 0, 2, part = 1, parts = 2)))
        assertTrue(inbox.receive(part(png, "../../evil", 1, 2, "image/png")))

        val files = inbox.pictures("../../evil")!!
        assertEquals(listOf("MySpeedPuzzling-1.jpg", "MySpeedPuzzling-2.png"), files.map(File::getName))
        assertArrayEquals(jpeg, files[0].readBytes())
        assertArrayEquals(png, files[1].readBytes())
        assertTrue("under our own folder", files.all { it.canonicalPath.startsWith(PictureInbox.root(cache.root).canonicalPath) })
        assertNull("another batch", inbox.pictures("other"))
    }

    @Test
    fun whatIsNoPictureOfThatTypeDropsTheWholeBatch() {
        val refused = mapOf(
            "other bytes" to part("<html>".toByteArray()),
            "another type than it says" to part(png),
            "a type we do not take" to part(type = "image/svg+xml"),
            "too many" to part(count = 11),
            "none" to part(count = 0),
            "the second first" to part(index = 1, count = 2),
            "a later part first" to part(part = 1, parts = 2),
            "beyond the end" to part(part = 0, parts = 0),
            "no name" to part(batch = ""),
            "a long name" to part(batch = "x".repeat(65)),
            "no base64" to part().copy(data = "***"),
            "nothing" to part(ByteArray(0)),
            "too much at once" to part().copy(data = "A".repeat(PictureInbox.MAX_PART + 4))
        )
        for ((why, wrong) in refused) {
            val inbox = inbox()
            assertFalse(why, inbox.receive(wrong))
            assertNull(why, inbox.pictures(wrong.batch))
            assertEquals(why, 0, folders())
        }
        assertFalse("not readable", inbox(readable = false).receive(part()))

        val inbox = inbox()
        assertTrue(inbox.receive(part(count = 2)))
        assertFalse("the first picture sent twice", inbox.receive(part(count = 2)))
        assertFalse("and the rest of a dropped batch", inbox.receive(part(index = 1, count = 2)))
        assertEquals(0, folders())
    }

    @Test
    fun aPictureAndABatchHaveTheirSize() {
        val piece = ByteArray(1024 * 1024).also { jpeg.copyInto(it) }
        val one = inbox()
        assertTrue((0 until 8).all { one.receive(part(piece, part = it, parts = 9)) })
        assertFalse("9 MB", one.receive(part(piece, part = 8, parts = 9)))

        val many = inbox()
        assertTrue((0 until 5).all { index -> (0 until 8).all { many.receive(part(piece, index = index, count = 6, part = it, parts = 8)) } })
        assertFalse("more than 40 MB together", many.receive(part(piece, index = 5, count = 6, part = 0, parts = 8)))
        assertEquals(0, folders())
    }

    @Test
    fun oldPicturesGoWithTheNextBatchButNotTheOnesJustShared() {
        val inbox = inbox()
        inbox.receive(part(batch = "a"))
        val first = inbox.pictures("a")!!.single()
        inbox.receive(part(batch = "b"))
        assertTrue("the app that took it may still be reading", first.exists())

        time = System.currentTimeMillis() + 2 * 60 * 60 * 1000L
        inbox.receive(part(batch = "c"))
        assertFalse(first.exists())
        assertEquals(1, folders())
    }

    @Test
    fun theContractsWords() {
        assertEquals("""{"result":"received"}""", PictureShare.reply(PictureShare.RECEIVED))
        assertEquals("""{"saves":true,"stories":false}""", PictureShare.abilities(saves = true, stories = false))
        assertEquals(part(), PictureShare.part(JSONObject("""{"batch":"b","index":0,"count":1,"type":"image/jpeg","part":0,"parts":1,"data":"${part().data}"}""")))
        assertNull(PictureShare.part(JSONObject("""{"batch":"b","index":"x"}""")))
        assertEquals("image/jpeg", PictureShare.typeOfAll(listOf(File("a.jpg"), File("b.jpg"))))
        assertEquals("image/*", PictureShare.typeOfAll(listOf(File("a.jpg"), File("b.png"))))
        assertTrue(InstagramStory.isAppId("1234567890"))
        for (wrong in listOf("", "12 3", "abc", "1&x=2", "1".repeat(33))) assertFalse(wrong, InstagramStory.isAppId(wrong))
    }
}
