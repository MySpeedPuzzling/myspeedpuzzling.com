package com.myspeedpuzzling.app.widget

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import android.graphics.PorterDuff
import android.graphics.PorterDuffXfermode
import android.graphics.RectF
import android.graphics.Typeface
import java.text.NumberFormat
import java.time.LocalDate
import java.time.Month
import java.time.YearMonth
import java.time.format.TextStyle
import java.time.temporal.WeekFields
import java.util.Locale
import kotlin.math.min

/**
 * The month's active days or the year's solves per month, drawn as two masks the widget tints ([lit] with the brand's
 * number colour, [quiet] with its ink), so one drawing serves light and dark mode. Drawn, not built from boxes: a
 * calendar is 42 cells and Glance draws at most 10 children per row or column.
 */
class StatsActivityImage private constructor(val lit: Bitmap, val quiet: Bitmap) {
    companion object {
        /** A strip with a cell per day (a 4×2 widget has no room for a calendar) */
        fun days(key: String, active: List<Int>, today: LocalDate, width: Int, height: Int): StatsActivityImage? {
            val month = month(key) ?: return null
            return draw(width, height) { lit, quiet ->
                val count = month.lengthOfMonth()
                val pitch = width.toFloat() / count
                val cell = pitch * 0.72f
                for (day in 1..count) {
                    val left = (day - 1) * pitch + (pitch - cell) / 2
                    val box = RectF(left, 0f, left + cell, height.toFloat())
                    if (day in active) lit.drawRoundRect(box, cell / 2, cell / 2, paint()) else quiet.drawRoundRect(box, cell / 2, cell / 2, paint(if (month.atDay(day).isAfter(today)) FUTURE else PAST))
                }
            }
        }

        /** The calendar page: weekdays on top, the active days filled, today outlined */
        fun calendar(key: String, active: List<Int>, today: LocalDate, width: Int, height: Int, density: Float): StatsActivityImage? {
            val month = month(key) ?: return null
            val locale = Locale.getDefault()
            val grid = MonthGrid(month, WeekFields.of(locale).firstDayOfWeek)
            return draw(width, height) { lit, quiet ->
                val headerHeight = min(height / (grid.weeks + 1f), 18 * density)
                val cellWidth = width / 7f
                val cellHeight = (height - headerHeight) / grid.weeks
                val text = min(min(cellWidth, cellHeight) * 0.52f, 13 * density)
                for (column in 0..6) {
                    val name = grid.weekday(column).getDisplayName(TextStyle.NARROW_STANDALONE, locale)
                    quiet.centered(name, (column + 0.5f) * cellWidth, headerHeight * 0.42f, letters(min(headerHeight * 0.62f, 10 * density), LABEL, bold = true))
                }
                val gap = 1.5f * density
                for (day in 1..grid.days) {
                    val x = (grid.column(day) + 0.5f) * cellWidth
                    val y = headerHeight + (grid.row(day) + 0.5f) * cellHeight
                    val halfHeight = cellHeight / 2 - gap
                    val halfWidth = min(cellWidth / 2 - gap, halfHeight * 1.5f)
                    val box = RectF(x - halfWidth, y - halfHeight, x + halfWidth, y + halfHeight)
                    val radius = min(halfHeight, 9 * density)
                    val date = month.atDay(day)
                    if (day in active) {
                        lit.drawRoundRect(box, radius, radius, paint())
                        // Cut out: the card's own colour shows through, dark on light or light on navy
                        lit.centered(digits(day), x, y, letters(text, 1f, bold = true).apply { xfermode = PorterDuffXfermode(PorterDuff.Mode.CLEAR) })
                    } else {
                        quiet.centered(digits(day), x, y, letters(text, if (date.isAfter(today)) 0.4f else 0.8f))
                    }
                    if (date == today) {
                        val line = paint(if (day in active) 0f else 0.55f).apply {
                            style = Paint.Style.STROKE
                            strokeWidth = 1.5f * density
                        }
                        quiet.drawRoundRect(box, radius, radius, line)
                    }
                }
            }
        }

        /** Twelve bars; [labels] = the month's letter under each and its number over it */
        fun bars(key: String, perMonth: List<Int>, today: LocalDate, width: Int, height: Int, density: Float, labels: Boolean): StatsActivityImage? {
            val year = key.toIntOrNull() ?: return null
            val most = perMonth.maxOrNull()?.coerceAtLeast(1) ?: return null
            val locale = Locale.getDefault()
            return draw(width, height) { lit, quiet ->
                val pitch = width / 12f
                val bar = min(pitch * 0.66f, 22 * density)
                val below = if (labels) 15 * density else 0f
                val above = if (labels) 14 * density else 0f
                val room = height - below - above
                val stub = 4 * density
                for (number in 1..12) {
                    val solved = perMonth.getOrElse(number - 1) { 0 }
                    val x = (number - 0.5f) * pitch
                    val tall = if (solved == 0) stub else (room * solved / most).coerceAtLeast(2 * stub)
                    val box = RectF(x - bar / 2, height - below - tall, x + bar / 2, height - below)
                    val radius = min(bar / 2, min(tall / 2, 5 * density))
                    val future = YearMonth.of(year, number).isAfter(YearMonth.from(today))
                    if (solved > 0) lit.drawRoundRect(box, radius, radius, paint()) else quiet.drawRoundRect(box, radius, radius, paint(if (future) FUTURE else PAST))
                    if (labels) {
                        quiet.centered(Month.of(number).getDisplayName(TextStyle.NARROW_STANDALONE, locale), x, height - below * 0.42f, letters(min(10 * density, pitch * 0.6f), LABEL, bold = true))
                        if (solved > 0) quiet.centered(digits(solved), x, height - below - tall - 7 * density, letters(min(10 * density, pitch * 0.5f), 0.9f, bold = true))
                    }
                }
            }
        }

        private const val PAST = 0.2f
        private const val FUTURE = 0.1f
        private const val LABEL = 0.65f

        private fun month(key: String): YearMonth? = try { YearMonth.parse(key) } catch (_: Exception) { null }

        private fun digits(value: Int): String = NumberFormat.getIntegerInstance().format(value)

        private inline fun draw(width: Int, height: Int, drawing: (Canvas, Canvas) -> Unit): StatsActivityImage? {
            if (width <= 0 || height <= 0) return null
            val lit = Bitmap.createBitmap(width, height, Bitmap.Config.ARGB_8888)
            val quiet = Bitmap.createBitmap(width, height, Bitmap.Config.ARGB_8888)
            drawing(Canvas(lit), Canvas(quiet))
            return StatsActivityImage(lit, quiet)
        }

        private fun paint(strength: Float = 1f) = Paint(Paint.ANTI_ALIAS_FLAG).apply {
            color = Color.WHITE
            alpha = (255 * strength).toInt()
        }

        private fun letters(size: Float, strength: Float, bold: Boolean = false) = paint(strength).apply {
            textSize = size
            textAlign = Paint.Align.CENTER
            typeface = Typeface.create("sans-serif-medium", if (bold) Typeface.BOLD else Typeface.NORMAL)
        }

        private fun Canvas.centered(text: String, x: Float, y: Float, paint: Paint) = drawText(text, x, y - (paint.ascent() + paint.descent()) / 2, paint)
    }
}
