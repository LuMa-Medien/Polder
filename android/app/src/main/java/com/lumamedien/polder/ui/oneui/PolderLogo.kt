package com.lumamedien.polder.ui.oneui

import androidx.compose.foundation.Image
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import com.lumamedien.polder.R

/** Polder-Logo wie das App-Symbol (Zeitring mit Stapel Sicherungen auf Nachtblau), abgerundet wie ein One-UI-Symbol. */
@Composable
fun PolderLogo(logoSize: Dp = 96.dp, modifier: Modifier = Modifier) {
    Image(
        painter = painterResource(R.drawable.ic_polder_logo),
        contentDescription = null,
        modifier = modifier
            .size(logoSize)
            .clip(RoundedCornerShape(logoSize * 0.28f)),
    )
}
