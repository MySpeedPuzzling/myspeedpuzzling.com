package com.myspeedpuzzling.app

import java.io.File
import java.util.Base64
import java.util.UUID

/**
 * Pictures the page hands over part by part (PictureShareComponent, docs/features/mobile-apps/share-studio.md "What the shell
 * accepts"; iOS PictureInbox.swift): only JPEG and PNG, by their bytes whatever the page says, in order, within the limits -
 * else the whole batch goes. Files lie in a folder of our own under the cache, with names of our own: nothing the page sends ever
 * becomes a path. Pure (JVM-tested); one thread at a time.
 */
class PictureInbox(
    private val cacheDir: File,
    private val now: () -> Long = System::currentTimeMillis,
    /** Whether the file really is a picture of that type and of a size a phone can show */
    private val readable: (file: File, type: String) -> Boolean
) {
    data class Part(val batch: String, val index: Int, val count: Int, val type: String, val part: Int, val parts: Int, val data: String)

    private var batch: String? = null
    private var folder: File? = null
    private var count = 0
    private var expectedPart = 0
    private var bytesOfAll = 0L
    private val done = mutableListOf<File>()

    fun receive(part: Part): Boolean {
        if (part.batch != batch) start(part)
        val taken = try {
            fits(part) && keep(part)
        } catch (e: Exception) {
            // Not base64, or no room left in the phone
            false
        }
        if (!taken) drop()

        return taken
    }

    /** The batch's pictures in their order - null unless every one of them is here */
    fun pictures(batch: String): List<File>? = done.toList().takeIf { batch == this.batch && it.size == count && it.all(File::exists) }

    private fun start(first: Part) {
        removeOld(cacheDir, now())
        batch = first.batch
        count = first.count
        folder = File(root(cacheDir), UUID.randomUUID().toString())
        expectedPart = 0
        bytesOfAll = 0
        done.clear()
    }

    private fun fits(part: Part): Boolean =
        part.batch.length in 1..MAX_NAME && part.count in 1..MAX_PICTURES && part.count == count && part.type in EXTENSIONS &&
            part.index == done.size && part.index < count && part.part == expectedPart && part.part < part.parts &&
            part.data.length <= MAX_PART

    private fun keep(part: Part): Boolean {
        val file = File(folder ?: return false, "MySpeedPuzzling-${part.index + 1}.${EXTENSIONS.getValue(part.type)}")
        val bytes = Base64.getDecoder().decode(part.data)
        bytesOfAll += bytes.size
        if (bytesOfAll > MAX_ALL || file.length() + bytes.size > MAX_PICTURE) return false
        file.parentFile?.mkdirs()
        file.appendBytes(bytes)

        if (part.part < part.parts - 1) {
            expectedPart += 1
            return true
        }

        if (typeOf(file) != part.type || !readable(file, part.type)) return false
        done += file
        expectedPart = 0
        return true
    }

    private fun drop() {
        folder?.deleteRecursively()
        folder = null
        batch = null
        count = 0
        done.clear()
    }

    companion object {
        const val MAX_PICTURES = 10
        const val MAX_PICTURE = 8L * 1024 * 1024
        const val MAX_ALL = 40L * 1024 * 1024
        const val MAX_PART = 2 * 1024 * 1024
        const val MAX_SIDE = 8000
        private const val MAX_NAME = 64
        private const val KEPT_FOR = 60L * 60 * 1000
        private val EXTENSIONS = mapOf("image/jpeg" to "jpg", "image/png" to "png")
        private val PNG = byteArrayOf(0x89.toByte(), 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A)

        /** Also in res/xml/share_paths.xml */
        fun root(cacheDir: File) = File(cacheDir, "shared-pictures")

        /** Never right after a share: the app that took the picture may still be reading it */
        fun removeOld(cacheDir: File, now: Long = System.currentTimeMillis()) {
            root(cacheDir).listFiles()?.filter { now - it.lastModified() > KEPT_FOR }?.forEach(File::deleteRecursively)
        }

        private fun typeOf(file: File): String? {
            val start = ByteArray(PNG.size)
            file.inputStream().use { it.read(start) }

            return when {
                start.contentEquals(PNG) -> "image/png"
                start[0] == 0xFF.toByte() && start[1] == 0xD8.toByte() && start[2] == 0xFF.toByte() -> "image/jpeg"
                else -> null
            }
        }
    }
}
