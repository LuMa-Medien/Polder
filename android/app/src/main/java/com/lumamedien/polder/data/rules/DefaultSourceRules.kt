package com.lumamedien.polder.data.rules

/**
 * Eingebaute Startregeln (Spiegel von server/migrations/0002_source_rules.sql).
 * Gelten nur, bis die Regeln vom Server geladen sind.
 */
object DefaultSourceRules {
    const val VERSION = "builtin-1"

    val RULES: List<SourceRule> = listOf(
        SourceRule(10, "google_import", "Google-Import", "origin", "^google_takeout$"),
        SourceRule(100, "whatsapp", "WhatsApp", "ownerPackageName", "^com\\.whatsapp(\\.w4b)?$"),
        SourceRule(101, "whatsapp", "WhatsApp", "relativePath", "(^|/)(com\\.whatsapp(\\.w4b)?/)?WhatsApp( Business)?/"),
        SourceRule(110, "instagram", "Instagram", "ownerPackageName", "^com\\.instagram\\.android$"),
        SourceRule(111, "instagram", "Instagram", "relativePath", "(^|/)Instagram/"),
        SourceRule(120, "snapchat", "Snapchat", "ownerPackageName", "^com\\.snapchat\\.android$"),
        SourceRule(121, "snapchat", "Snapchat", "relativePath", "(^|/)Snapchat/"),
        SourceRule(130, "telegram", "Telegram", "ownerPackageName", "^org\\.telegram\\.(messenger|plus)"),
        SourceRule(131, "telegram", "Telegram", "relativePath", "(^|/)Telegram( Images| Video)?/"),
        SourceRule(140, "signal", "Signal", "ownerPackageName", "^org\\.thoughtcrime\\.securesms$"),
        SourceRule(141, "signal", "Signal", "relativePath", "(^|/)Signal/"),
        SourceRule(150, "messenger", "Messenger", "ownerPackageName", "^com\\.facebook\\.(orca|katana)$"),
        SourceRule(151, "messenger", "Messenger", "relativePath", "(^|/)(Messenger|Facebook)/"),
        SourceRule(160, "tiktok", "TikTok", "ownerPackageName", "^com\\.(zhiliaoapp\\.musically|ss\\.android\\.ugc\\.trill)$"),
        SourceRule(161, "tiktok", "TikTok", "relativePath", "(^|/)TikTok/"),
        SourceRule(170, "threema", "Threema", "ownerPackageName", "^ch\\.threema\\.app"),
        SourceRule(300, "screenshots", "Screenshots", "relativePath", "(^|/)Screenshots/"),
        SourceRule(310, "screen_recordings", "Bildschirmaufnahmen", "relativePath", "(^|/)Screen ?recordings/"),
        SourceRule(400, "camera", "Kamera", "relativePath", "^DCIM/(Camera|100ANDRO|OpenCamera)/"),
        SourceRule(
            401, "camera", "Kamera", "ownerPackageName",
            "^(com\\.sec\\.android\\.app\\.camera|com\\.google\\.android\\.GoogleCamera|com\\.android\\.camera2?|org\\.codeaurora\\.snapcam|net\\.sourceforge\\.opencamera)$",
        ),
        SourceRule(500, "download", "Downloads", "relativePath", "^Download/"),
    )
}
