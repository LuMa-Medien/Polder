-- Startregeln für die Herkunfts-Kategorien. Erste passende Regel (kleinste Priorität) gewinnt.
-- Muster sind reguläre Ausdrücke (case-insensitive) auf das jeweilige Rohdatenfeld.
INSERT INTO source_rules (priority, category_key, label, match_field, pattern) VALUES
    (10,  'google_import',     'Google-Import',        'origin',             '^google_takeout$'),

    (100, 'whatsapp',          'WhatsApp',             'owner_package_name', '^com\.whatsapp(\.w4b)?$'),
    (101, 'whatsapp',          'WhatsApp',             'relative_path',      '(^|/)(com\.whatsapp(\.w4b)?/)?WhatsApp( Business)?/'),
    (110, 'instagram',         'Instagram',            'owner_package_name', '^com\.instagram\.android$'),
    (111, 'instagram',         'Instagram',            'relative_path',      '(^|/)Instagram/'),
    (120, 'snapchat',          'Snapchat',             'owner_package_name', '^com\.snapchat\.android$'),
    (121, 'snapchat',          'Snapchat',             'relative_path',      '(^|/)Snapchat/'),
    (130, 'telegram',          'Telegram',             'owner_package_name', '^org\.telegram\.(messenger|plus)'),
    (131, 'telegram',          'Telegram',             'relative_path',      '(^|/)Telegram( Images| Video)?/'),
    (140, 'signal',            'Signal',               'owner_package_name', '^org\.thoughtcrime\.securesms$'),
    (141, 'signal',            'Signal',               'relative_path',      '(^|/)Signal/'),
    (150, 'messenger',         'Messenger',            'owner_package_name', '^com\.facebook\.(orca|katana)$'),
    (151, 'messenger',         'Messenger',            'relative_path',      '(^|/)(Messenger|Facebook)/'),
    (160, 'tiktok',            'TikTok',               'owner_package_name', '^com\.(zhiliaoapp\.musically|ss\.android\.ugc\.trill)$'),
    (161, 'tiktok',            'TikTok',               'relative_path',      '(^|/)TikTok/'),
    (170, 'threema',           'Threema',              'owner_package_name', '^ch\.threema\.app'),

    (300, 'screenshots',       'Screenshots',          'relative_path',      '(^|/)Screenshots/'),
    (310, 'screen_recordings', 'Bildschirmaufnahmen',  'relative_path',      '(^|/)Screen ?recordings/'),
    (400, 'camera',            'Kamera',               'relative_path',      '^DCIM/(Camera|100ANDRO|OpenCamera)/'),
    (401, 'camera',            'Kamera',               'owner_package_name', '^(com\.sec\.android\.app\.camera|com\.google\.android\.GoogleCamera|com\.android\.camera2?|org\.codeaurora\.snapcam|net\.sourceforge\.opencamera)$'),
    (500, 'download',          'Downloads',            'relative_path',      '^Download/');
