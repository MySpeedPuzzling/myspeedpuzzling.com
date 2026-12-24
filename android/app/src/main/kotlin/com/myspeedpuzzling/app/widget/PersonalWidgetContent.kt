package com.myspeedpuzzling.app.widget

import android.text.format.DateFormat
import androidx.compose.runtime.Composable
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.glance.GlanceModifier
import androidx.glance.Image
import androidx.glance.ImageProvider
import androidx.glance.LocalContext
import androidx.glance.LocalSize
import androidx.glance.action.clickable
import androidx.glance.appwidget.LinearProgressIndicator
import androidx.glance.appwidget.action.actionStartActivity
import androidx.glance.appwidget.cornerRadius
import androidx.glance.background
import androidx.glance.color.ColorProvider
import androidx.glance.layout.Alignment
import androidx.glance.layout.Box
import androidx.glance.layout.Column
import androidx.glance.layout.Row
import androidx.glance.layout.Spacer
import androidx.glance.layout.fillMaxHeight
import androidx.glance.layout.fillMaxSize
import androidx.glance.layout.fillMaxWidth
import androidx.glance.layout.height
import androidx.glance.layout.padding
import androidx.glance.layout.size
import androidx.glance.layout.width
import androidx.glance.text.FontWeight
import androidx.glance.text.Text
import androidx.glance.text.TextStyle
import com.myspeedpuzzling.app.R
import java.util.Date
import java.util.Locale

/**
 * The personal widget modes (docs/features/mobile-apps/widget.md "Personal widget"): "My stats" (this month's solves,
 * level, MSP Rating) and "Puzzlers I follow" (their newest results). Same look as the community widget; signed out = one
 * line asking to open the app signed in, nothing of a previous account.
 */
@Composable
internal fun PersonalContent(mode: WidgetMode, snapshot: PersonalSnapshot?, signedIn: Boolean) {
    val context = LocalContext.current
    val size = LocalSize.current
    Box(
        modifier = GlanceModifier
            .fillMaxSize()
            .background(ImageProvider(R.drawable.widget_background))
            .cornerRadius(22.dp)
            .clickable(actionStartActivity(CommunityWidgetIntents.openTab(context, mode.tab, mode.key)))
            .padding(14.dp),
    ) {
        when {
            !signedIn -> Message(mode, context.getString(R.string.widget_sign_in))
            snapshot == null -> Message(mode, context.getString(R.string.widget_loading))
            mode == WidgetMode.FOLLOWING -> Following(snapshot, wide = size.width >= MEDIUM_WIDTH, height = size.height)
            size.width >= MEDIUM_WIDTH && size.height >= LARGE_HEIGHT -> MeLarge(snapshot, followed = meLargeFollowed(size.height >= TALL_HEIGHT))
            size.width >= MEDIUM_WIDTH -> MeMedium(snapshot)
            else -> MeSmall(snapshot)
        }
    }
}

private val track = ColorProvider(day = Color(0x262C3679), night = Color(0x33FFFFFF))

@Composable
private fun Message(mode: WidgetMode, text: String) {
    Column {
        PersonalHeader(mode)
        Spacer(GlanceModifier.height(10.dp))
        Text(text = text, style = TextStyle(color = Brand.ink, fontSize = 13.sp, fontWeight = FontWeight.Medium))
    }
}

@Composable
private fun PersonalHeader(mode: WidgetMode, month: String? = null) {
    val context = LocalContext.current
    val title = when (mode) {
        WidgetMode.FOLLOWING -> context.getString(R.string.widget_following)
        else -> month?.let(WidgetFormat::monthName) ?: context.getString(R.string.widget_this_month)
    }
    Row(verticalAlignment = Alignment.CenterVertically) {
        Image(provider = ImageProvider(R.drawable.widget_mark), contentDescription = null, modifier = GlanceModifier.size(20.dp))
        Spacer(GlanceModifier.width(6.dp))
        Text(text = title.uppercase(Locale.getDefault()), style = TextStyle(color = Brand.secondary, fontSize = 11.sp, fontWeight = FontWeight.Bold), maxLines = 1)
    }
}

@Composable
private fun MonthNumbers(snapshot: PersonalSnapshot) {
    val context = LocalContext.current
    Column {
        Text(text = number(snapshot.month.solved.toLong()), style = TextStyle(color = Brand.number, fontSize = 34.sp, fontWeight = FontWeight.Bold), maxLines = 1)
        Text(text = context.getString(R.string.widget_solved), style = TextStyle(color = Brand.ink, fontSize = 13.sp, fontWeight = FontWeight.Medium), maxLines = 1)
    }
}

/** The one-line summary under the small widget's number: level, else the rating */
@Composable
private fun ShortLine(snapshot: PersonalSnapshot) {
    val context = LocalContext.current
    val text = snapshot.progress?.let { "⭐ " + context.getString(R.string.widget_level, it.level) }
        ?: snapshot.rating?.let { "🏆 " + context.getString(R.string.widget_rating) + " " + number(it.rating.toLong()) }
        ?: return
    Text(text = text, style = TextStyle(color = Brand.secondary, fontSize = 12.sp), maxLines = 1)
}

@Composable
private fun MeSmall(snapshot: PersonalSnapshot) {
    Column(modifier = GlanceModifier.fillMaxSize()) {
        PersonalHeader(WidgetMode.ME, snapshot.month.month)
        Spacer(GlanceModifier.defaultWeight())
        MonthNumbers(snapshot)
        ShortLine(snapshot)
    }
}

@Composable
private fun MeMedium(snapshot: PersonalSnapshot) {
    Row(modifier = GlanceModifier.fillMaxSize()) {
        Column(modifier = GlanceModifier.defaultWeight().fillMaxHeight()) {
            PersonalHeader(WidgetMode.ME, snapshot.month.month)
            Spacer(GlanceModifier.defaultWeight())
            MonthNumbers(snapshot)
        }
        Spacer(GlanceModifier.width(10.dp))
        Progress(snapshot, GlanceModifier.defaultWeight().fillMaxHeight())
    }
}

/** Level + MSP Rating card - each only when the server sent it (opted out, not shown yet, no rating = left out) */
@Composable
private fun Progress(snapshot: PersonalSnapshot, modifier: GlanceModifier) {
    val context = LocalContext.current
    Column(modifier = modifier.background(ImageProvider(R.drawable.widget_card)).cornerRadius(14.dp).padding(10.dp)) {
        val progress = snapshot.progress
        val rating = snapshot.rating
        if (progress != null) {
            Text(text = "⭐ " + context.getString(R.string.widget_level_label).uppercase(Locale.getDefault()), style = TextStyle(color = Brand.coral, fontSize = 10.sp, fontWeight = FontWeight.Bold), maxLines = 1)
            Text(text = progress.level.toString(), style = TextStyle(color = Brand.ink, fontSize = 24.sp, fontWeight = FontWeight.Bold), maxLines = 1)
            LinearProgressIndicator(progress = progress.levelProgress, modifier = GlanceModifier.fillMaxWidth().height(5.dp), color = Brand.number, backgroundColor = track)
            progress.xpToNextLevel?.let {
                Text(text = context.getString(R.string.widget_xp_to_next, number(it), progress.level + 1), style = TextStyle(color = Brand.secondary, fontSize = 11.sp), maxLines = 1)
            }
        }
        if (progress != null && rating != null) Spacer(GlanceModifier.height(6.dp))
        if (rating != null) {
            Text(text = "🏆 " + context.getString(R.string.widget_rating).uppercase(Locale.getDefault()), style = TextStyle(color = Brand.coral, fontSize = 10.sp, fontWeight = FontWeight.Bold), maxLines = 1)
            Text(text = number(rating.rating.toLong()), style = TextStyle(color = Brand.ink, fontSize = if (progress == null) 24.sp else 18.sp, fontWeight = FontWeight.Bold), maxLines = 1)
            Text(text = context.getString(R.string.widget_rating_rank, number(rating.rank.toLong()), number(rating.total.toLong())), style = TextStyle(color = Brand.secondary, fontSize = 11.sp), maxLines = 1)
        }
        if (progress == null && rating == null) {
            Text(text = context.getString(R.string.widget_pieces_count, 500) + " · " + context.getString(R.string.widget_rating), style = TextStyle(color = Brand.secondary, fontSize = 11.sp), maxLines = 2)
            Text(text = context.getString(R.string.widget_rating_none), style = TextStyle(color = Brand.ink, fontSize = 13.sp, fontWeight = FontWeight.Medium), maxLines = 3)
        }
    }
}

@Composable
private fun MeLarge(snapshot: PersonalSnapshot, followed: Int) {
    val context = LocalContext.current
    Column(modifier = GlanceModifier.fillMaxSize()) {
        Row(modifier = GlanceModifier.fillMaxWidth().height(CARDS_HEIGHT)) {
            Column(modifier = GlanceModifier.defaultWeight()) {
                PersonalHeader(WidgetMode.ME, snapshot.month.month)
                Spacer(GlanceModifier.height(6.dp))
                MonthNumbers(snapshot)
            }
            Spacer(GlanceModifier.width(10.dp))
            Progress(snapshot, GlanceModifier.defaultWeight().height(CARDS_HEIGHT))
        }
        if (snapshot.following.isNotEmpty()) {
            Column(modifier = GlanceModifier.fillMaxWidth().padding(top = 10.dp)) {
                Text(text = "👥 " + context.getString(R.string.widget_following).uppercase(Locale.getDefault()), style = TextStyle(color = Brand.coral, fontSize = 11.sp, fontWeight = FontWeight.Bold), maxLines = 1)
                snapshot.following.take(followed).forEach {
                    Spacer(GlanceModifier.height(6.dp))
                    FollowedRow(it)
                }
            }
        }
    }
}

/** Level + rating card (both lines and the rank) - 140 dp clipped the rank line on a Pixel */
private val CARDS_HEIGHT = 156.dp

/** From this height the "My stats" layout has room for two followed results under the cards */
internal val TALL_HEIGHT = 340.dp

/** Followed results under the cards: one at the large size (280 dp), two from [TALL_HEIGHT] */
internal fun meLargeFollowed(tall: Boolean): Int = if (tall) 2 else 1

/**
 * The rows of "Puzzlers I follow" at the widget's own height: as many as fit (up to the five the server sends), sharing the
 * room between them - as on the iPhone. Fewer results than fit stay cards of [CARD] dp instead of growing.
 */
internal data class FollowingLayout(val rows: Int, val rowHeight: Float) {
    companion object {
        const val MAX_ROWS = 5
        const val GAP = 6f

        /** The two lines of a row (13 + 11 sp) and a little air */
        private const val LINES = 34f
        private const val AIR = 8f
        private const val CARD = 64f

        /** Padding (2 x 14) and the header: its 20 dp mark, with a large font its line of text (11 sp) */
        private const val PADDING = 28f
        private const val MARK = 20f
        private const val TITLE = 15f

        fun of(height: Float, results: Int, fontScale: Float = 1f): FollowingLayout {
            val scale = fontScale.coerceAtLeast(1f)
            val room = height - PADDING - maxOf(MARK, TITLE * scale)
            val lowest = LINES * scale + AIR + GAP
            val fitting = (room / lowest).toInt().coerceIn(1, MAX_ROWS)
            val rows = minOf(results, fitting)
            val share = room / rows - GAP
            return FollowingLayout(rows, if (rows < fitting) minOf(share, CARD) else share)
        }
    }
}

@Composable
private fun Following(snapshot: PersonalSnapshot, wide: Boolean, height: Dp) {
    val context = LocalContext.current
    Column(modifier = GlanceModifier.fillMaxSize()) {
        PersonalHeader(WidgetMode.FOLLOWING)
        if (snapshot.following.isEmpty()) {
            Spacer(GlanceModifier.height(10.dp))
            Text(text = context.getString(R.string.widget_following_empty), style = TextStyle(color = Brand.ink, fontSize = 13.sp, fontWeight = FontWeight.Medium))
        } else if (!wide) {
            Spacer(GlanceModifier.defaultWeight())
            FollowedCompact(snapshot.following.first())
        } else {
            val layout = FollowingLayout.of(height.value, snapshot.following.size, context.resources.configuration.fontScale)
            // A Column of their own: Glance draws at most 10 children per Column
            Column(modifier = GlanceModifier.fillMaxWidth()) {
                snapshot.following.take(layout.rows).forEach {
                    Box(modifier = GlanceModifier.fillMaxWidth().padding(top = FollowingLayout.GAP.dp)) {
                        FollowedRow(it, GlanceModifier.height(layout.rowHeight.dp).padding(horizontal = 10.dp))
                    }
                }
            }
        }
    }
}

/** The small widget: one result, big time */
@Composable
private fun FollowedCompact(result: PersonalSnapshot.Followed) {
    val context = LocalContext.current
    Column {
        Text(text = resultValue(result) ?: "✓", style = TextStyle(color = Brand.number, fontSize = 26.sp, fontWeight = FontWeight.Bold), maxLines = 1)
        Text(text = WidgetFormat.flag(result.country) + result.names(), style = TextStyle(color = Brand.ink, fontSize = 13.sp, fontWeight = FontWeight.Medium), maxLines = 1)
        Text(text = result.puzzle, style = TextStyle(color = Brand.secondary, fontSize = 12.sp), maxLines = 1)
        Text(text = context.getString(R.string.widget_pieces_count, result.pieces), style = TextStyle(color = Brand.secondary, fontSize = 11.sp), maxLines = 1)
    }
}

@Composable
private fun FollowedRow(result: PersonalSnapshot.Followed, modifier: GlanceModifier = GlanceModifier.padding(horizontal = 10.dp, vertical = 6.dp)) {
    val context = LocalContext.current
    Row(
        modifier = modifier.fillMaxWidth().background(ImageProvider(R.drawable.widget_card)).cornerRadius(10.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Column(modifier = GlanceModifier.defaultWeight()) {
            Text(text = WidgetFormat.flag(result.country) + result.names(), style = TextStyle(color = Brand.ink, fontSize = 13.sp, fontWeight = FontWeight.Medium), maxLines = 1)
            Text(text = result.puzzle + " · " + context.getString(R.string.widget_pieces_count, result.pieces), style = TextStyle(color = Brand.secondary, fontSize = 11.sp), maxLines = 1)
        }
        Column(horizontalAlignment = Alignment.End) {
            resultValue(result)?.let { Text(text = it, style = TextStyle(color = Brand.ink, fontSize = 14.sp, fontWeight = FontWeight.Bold), maxLines = 1) }
            // The clock time it was added, like the community widget: never wrong between two refreshes
            result.at?.let { Text(text = DateFormat.getTimeFormat(context).format(Date(it.toEpochMilli())), style = TextStyle(color = Brand.secondary, fontSize = 11.sp), maxLines = 1) }
        }
    }
}

/** The time, "412/1000" for an unfinished result, nothing for a relax solve */
private fun resultValue(result: PersonalSnapshot.Followed): String? = when {
    result.seconds != null -> WidgetFormat.duration(result.seconds)
    result.piecesPlaced != null -> "${result.piecesPlaced}/${result.pieces}"
    else -> null
}
