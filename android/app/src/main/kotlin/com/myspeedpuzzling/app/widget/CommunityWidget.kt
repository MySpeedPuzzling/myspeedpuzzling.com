package com.myspeedpuzzling.app.widget

import android.content.Context
import android.icu.text.CompactDecimalFormat
import android.text.format.DateFormat
import androidx.compose.runtime.Composable
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.unit.DpSize
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.datastore.preferences.core.booleanPreferencesKey
import androidx.datastore.preferences.core.stringPreferencesKey
import androidx.glance.GlanceId
import androidx.glance.currentState
import androidx.glance.state.PreferencesGlanceStateDefinition
import androidx.glance.GlanceModifier
import androidx.glance.Image
import androidx.glance.ImageProvider
import androidx.glance.LocalContext
import androidx.glance.LocalSize
import androidx.glance.action.clickable
import androidx.glance.appwidget.GlanceAppWidget
import androidx.glance.appwidget.SizeMode
import androidx.glance.appwidget.action.actionStartActivity
import androidx.glance.appwidget.cornerRadius
import androidx.glance.appwidget.provideContent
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
import androidx.glance.unit.ColorProvider
import com.myspeedpuzzling.app.R
import java.text.NumberFormat
import java.util.Date
import java.util.Locale

/**
 * The home-screen widget (docs/features/mobile-apps/widget.md): the community's last 24 hours. One placed before 1.1.0,
 * when this widget still asked what to show, may hold another mode in its state (WidgetMode) and keeps it: the player's own
 * month, level and MSP Rating, or the newest results of the puzzlers they follow (PersonalWidgetContent.kt). New ones are
 * StatsWidget and FollowingWidget. Draws what CommunityWidgetWorker stored - provideGlance never fetches
 * and never schedules.
 */
class CommunityWidget : GlanceAppWidget() {
    override val sizeMode = SizeMode.Responsive(setOf(SMALL, MEDIUM, LARGE, TALL) + FOLLOWING_HEIGHTS)

    // The worker writes each fetched payload into the widget's Glance state as well: a running session recomposes on
    // update() but does not call provideGlance again, so the payload must be read inside the composition
    override val stateDefinition = PreferencesGlanceStateDefinition

    override suspend fun provideGlance(context: Context, id: GlanceId) {
        val stored = CommunityWidgetStore(context).json()
        val auth = WidgetAuthStore(context)
        val storedPersonal = auth.personalJson()
        val storedSignedIn = auth.token() != null
        provideContent {
            InAppLanguage {
                val mode = WidgetMode.fromKey(currentState(MODE_KEY))
                if (mode.personal) {
                    // Never written yet = what the app has stored; "" = written as none (signed out, another account)
                    val personal = (currentState(PERSONAL_KEY) ?: storedPersonal)?.ifEmpty { null }
                    PersonalContent(mode, personal?.let(PersonalSnapshot::parse), currentState(SIGNED_IN_KEY) ?: storedSignedIn)
                } else {
                    val json = currentState(SNAPSHOT_KEY) ?: stored
                    Content(json?.let(CommunitySnapshot::parse))
                }
            }
        }
    }

    companion object {
        val SNAPSHOT_KEY = stringPreferencesKey("community_v1")
        val MODE_KEY = stringPreferencesKey("mode")
        val PERSONAL_KEY = stringPreferencesKey("me_v1")
        val SIGNED_IN_KEY = booleanPreferencesKey("signed_in")

        val SMALL = DpSize(120.dp, 120.dp)
        val MEDIUM = DpSize(250.dp, 120.dp)
        val LARGE = DpSize(250.dp, 280.dp)

        /** Only the personal "My stats" layout uses the extra height (two followed results); the community one stays Large */
        val TALL = DpSize(250.dp, 340.dp)

        /**
         * More heights for a widget placed as "Puzzlers I follow" before 1.1.0: its rows share the height (FollowingLayout),
         * and here only of the largest size that fits. The other modes draw what they draw at the sizes above.
         */
        private val FOLLOWING_HEIGHTS = listOf(150, 200, 240, 310, 370, 400, 430, 460, 490).map { DpSize(250.dp, it.dp) }
    }
}

/** The brand: coral, indigo, navy; the light ground is the Prism tint of the app icon (res/drawable/widget_background) */
internal object Brand {
    val coral = ColorProvider(day = Color(0xFFFE696A), night = Color(0xFFFF7E7F))
    val ink = ColorProvider(day = Color(0xFF2C3679), night = Color(0xFFFFFFFF))
    val secondary = ColorProvider(day = Color(0xB82C3679), night = Color(0xB8FFFFFF))
    val number = ColorProvider(day = Color(0xFF4E54C8), night = Color(0xFFFF7E7F))
}

@Composable
private fun Content(snapshot: CommunitySnapshot?) {
    val context = LocalContext.current
    val size = LocalSize.current
    Box(
        modifier = GlanceModifier
            .fillMaxSize()
            .background(ImageProvider(R.drawable.widget_background))
            .cornerRadius(22.dp)
            .clickable(actionStartActivity(CommunityWidgetIntents.openTab(context, CommunityWidgetIntents.COMMUNITY)))
            .padding(14.dp),
    ) {
        when {
            snapshot == null -> Column { Header(); Spacer(GlanceModifier.height(10.dp)); Text(text = context.getString(R.string.widget_unavailable), style = TextStyle(color = Brand.secondary, fontSize = 13.sp)) }
            size.width >= MEDIUM_WIDTH && size.height >= LARGE_HEIGHT -> Large(snapshot)
            size.width >= MEDIUM_WIDTH -> Medium(snapshot)
            else -> Small(snapshot)
        }
    }
}

internal val MEDIUM_WIDTH = 250.dp
internal val LARGE_HEIGHT = 280.dp

@Composable
private fun Header() {
    val context = LocalContext.current
    Row(verticalAlignment = Alignment.CenterVertically) {
        Image(provider = ImageProvider(R.drawable.widget_mark), contentDescription = null, modifier = GlanceModifier.size(20.dp))
        Spacer(GlanceModifier.width(6.dp))
        Text(
            text = context.getString(R.string.widget_last24h).uppercase(Locale.getDefault()),
            style = TextStyle(color = Brand.secondary, fontSize = 11.sp, fontWeight = FontWeight.Bold),
            maxLines = 1,
        )
    }
}

@Composable
private fun Numbers(snapshot: CommunitySnapshot, showPieces: Boolean) {
    val context = LocalContext.current
    Column {
        Text(text = number(snapshot.solved.toLong()), style = TextStyle(color = Brand.number, fontSize = 34.sp, fontWeight = FontWeight.Bold), maxLines = 1)
        Text(text = context.getString(R.string.widget_solved), style = TextStyle(color = Brand.ink, fontSize = 13.sp, fontWeight = FontWeight.Medium), maxLines = 1)
        Spacer(GlanceModifier.height(6.dp))
        StatLine("👥", number(snapshot.puzzlers.toLong()), context.getString(R.string.widget_puzzlers))
        val fastest = snapshot.fastest
        val fastestSeconds = fastest?.seconds
        if (showPieces || fastest == null || fastestSeconds == null) {
            StatLine("🧩", compact(snapshot.pieces), context.getString(R.string.widget_pieces))
        } else {
            StatLine("⚡", WidgetFormat.duration(fastestSeconds), context.getString(R.string.widget_pieces_count, fastest.pieces))
        }
    }
}

@Composable
private fun StatLine(symbol: String, value: String, label: String) {
    Text(
        text = "$symbol $value $label",
        style = TextStyle(color = Brand.secondary, fontSize = 12.sp),
        maxLines = 1,
    )
}

@Composable
private fun Small(snapshot: CommunitySnapshot) {
    Column(modifier = GlanceModifier.fillMaxSize()) {
        Header()
        Spacer(GlanceModifier.defaultWeight())
        Numbers(snapshot, showPieces = false)
    }
}

@Composable
private fun Medium(snapshot: CommunitySnapshot) {
    Row(modifier = GlanceModifier.fillMaxSize()) {
        Column(modifier = GlanceModifier.defaultWeight().fillMaxHeight()) {
            Header()
            Spacer(GlanceModifier.defaultWeight())
            Numbers(snapshot, showPieces = true)
        }
        Spacer(GlanceModifier.width(10.dp))
        Highlight(snapshot, GlanceModifier.defaultWeight().fillMaxHeight())
    }
}

@Composable
private fun Highlight(snapshot: CommunitySnapshot, modifier: GlanceModifier) {
    val context = LocalContext.current
    Column(modifier = modifier.background(ImageProvider(R.drawable.widget_card)).cornerRadius(14.dp).padding(10.dp)) {
        val fastest = snapshot.fastest
        val fastestSeconds = fastest?.seconds
        val latest = snapshot.latest.firstOrNull()
        when {
            fastest != null && fastestSeconds != null -> {
                Text(text = "⚡ " + context.getString(R.string.widget_fastest).uppercase(Locale.getDefault()), style = TextStyle(color = Brand.coral, fontSize = 10.sp, fontWeight = FontWeight.Bold), maxLines = 1)
                Text(text = WidgetFormat.duration(fastestSeconds), style = TextStyle(color = Brand.ink, fontSize = 28.sp, fontWeight = FontWeight.Bold), maxLines = 1)
                SolveCaption(fastest)
            }
            snapshot.mostSolved != null -> {
                val mostSolved = snapshot.mostSolved
                Text(text = "🔥 " + context.getString(R.string.widget_most_solved).uppercase(Locale.getDefault()), style = TextStyle(color = Brand.coral, fontSize = 10.sp, fontWeight = FontWeight.Bold), maxLines = 1)
                Text(text = context.getString(R.string.widget_solved_times, mostSolved.solves), style = TextStyle(color = Brand.ink, fontSize = 24.sp, fontWeight = FontWeight.Bold), maxLines = 1)
                Text(text = mostSolved.puzzle, style = TextStyle(color = Brand.ink, fontSize = 13.sp, fontWeight = FontWeight.Medium), maxLines = 2)
                Text(
                    text = context.getString(R.string.widget_pieces_count, mostSolved.pieces) + (mostSolved.brand?.let { " · $it" } ?: ""),
                    style = TextStyle(color = Brand.secondary, fontSize = 11.sp),
                    maxLines = 1,
                )
            }
            latest != null -> {
                Text(text = "✨ " + context.getString(R.string.widget_latest).uppercase(Locale.getDefault()), style = TextStyle(color = Brand.coral, fontSize = 10.sp, fontWeight = FontWeight.Bold), maxLines = 1)
                Spacer(GlanceModifier.height(4.dp))
                SolveCaption(latest)
            }
            else -> Text(text = context.getString(R.string.widget_quiet), style = TextStyle(color = Brand.ink, fontSize = 13.sp, fontWeight = FontWeight.Medium))
        }
    }
}

@Composable
private fun SolveCaption(solve: CommunitySnapshot.Solve) {
    val context = LocalContext.current
    Text(text = solve.puzzle, style = TextStyle(color = Brand.ink, fontSize = 13.sp, fontWeight = FontWeight.Medium), maxLines = 1)
    Text(text = WidgetFormat.flag(solve.country) + solve.player, style = TextStyle(color = Brand.secondary, fontSize = 12.sp), maxLines = 1)
    Text(
        text = context.getString(R.string.widget_pieces_count, solve.pieces) + (solve.brand?.let { " · $it" } ?: ""),
        style = TextStyle(color = Brand.secondary, fontSize = 11.sp),
        maxLines = 1,
    )
}

@Composable
private fun Large(snapshot: CommunitySnapshot) {
    val context = LocalContext.current
    Column(modifier = GlanceModifier.fillMaxSize()) {
        Row(modifier = GlanceModifier.fillMaxWidth().height(130.dp)) {
            Column(modifier = GlanceModifier.defaultWeight()) {
                Header()
                Spacer(GlanceModifier.height(4.dp))
                Numbers(snapshot, showPieces = true)
            }
            Spacer(GlanceModifier.width(10.dp))
            Highlight(snapshot, GlanceModifier.defaultWeight().height(130.dp))
        }
        if (snapshot.latest.isNotEmpty()) {
            // Glance draws at most 10 children per Column (the 11th was dropped): the latest solves get one of their own
            Column(modifier = GlanceModifier.fillMaxWidth().padding(top = 10.dp)) {
                Text(text = "✨ " + context.getString(R.string.widget_latest).uppercase(Locale.getDefault()), style = TextStyle(color = Brand.coral, fontSize = 11.sp, fontWeight = FontWeight.Bold), maxLines = 1)
                snapshot.latest.take(MAX_LATEST).forEach { solve ->
                    Spacer(GlanceModifier.height(6.dp))
                    LatestRow(solve)
                }
            }
        }
        Spacer(GlanceModifier.defaultWeight())
        snapshot.allTimeSolved?.let {
            Text(
                text = context.getString(R.string.widget_all_time, number(it)),
                style = TextStyle(color = Brand.secondary, fontSize = 11.sp),
                maxLines = 1,
                modifier = GlanceModifier.fillMaxWidth(),
            )
        }
    }
}

@Composable
private fun LatestRow(solve: CommunitySnapshot.Solve) {
    val context = LocalContext.current
    Row(
        modifier = GlanceModifier.fillMaxWidth().background(ImageProvider(R.drawable.widget_card)).cornerRadius(10.dp).padding(horizontal = 10.dp, vertical = 6.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Column(modifier = GlanceModifier.defaultWeight()) {
            Text(text = WidgetFormat.flag(solve.country) + solve.player, style = TextStyle(color = Brand.ink, fontSize = 13.sp, fontWeight = FontWeight.Medium), maxLines = 1)
            Text(text = solve.puzzle + " · " + context.getString(R.string.widget_pieces_count, solve.pieces), style = TextStyle(color = Brand.secondary, fontSize = 11.sp), maxLines = 1)
        }
        Column(horizontalAlignment = Alignment.End) {
            solve.seconds?.let { Text(text = WidgetFormat.duration(it), style = TextStyle(color = Brand.ink, fontSize = 14.sp, fontWeight = FontWeight.Bold), maxLines = 1) }
            // The clock time it was added: never wrong between two refreshes, unlike a counting "x min ago"
            solve.at?.let { Text(text = DateFormat.getTimeFormat(context).format(Date(it.toEpochMilli())), style = TextStyle(color = Brand.secondary, fontSize = 11.sp), maxLines = 1) }
        }
    }
}


internal fun number(value: Long): String = NumberFormat.getIntegerInstance().format(value)

private fun compact(value: Long): String = CompactDecimalFormat.getInstance(Locale.getDefault(), CompactDecimalFormat.CompactStyle.SHORT).format(value)

/** Latest solves in the large widget: a title + spacer/row pairs stay within Glance's 10 children per Column */
private const val MAX_LATEST = 4
