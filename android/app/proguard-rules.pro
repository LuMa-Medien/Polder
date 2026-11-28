# kotlinx.serialization
-keepattributes *Annotation*, InnerClasses
-dontnote kotlinx.serialization.**
-keepclassmembers class kotlinx.serialization.json.** { *** Companion; }
-keepclasseswithmembers class kotlinx.serialization.json.** { kotlinx.serialization.KSerializer serializer(...); }
-keep,includedescriptorclasses class com.lumamedien.polder.**$$serializer { *; }
-keepclassmembers class com.lumamedien.polder.** { *** Companion; }
-keepclasseswithmembers class com.lumamedien.polder.** { kotlinx.serialization.KSerializer serializer(...); }
# Retrofit
-keepattributes Signature, Exceptions
-keep,allowobfuscation,allowshrinking interface retrofit2.Call
-keep,allowobfuscation,allowshrinking class retrofit2.Response
-keep,allowobfuscation,allowshrinking class kotlin.coroutines.Continuation
# DTOs (kotlinx.serialization) und typsichere Navigationsrouten vollständig behalten
-keep class com.lumamedien.polder.data.remote.dto.** { *; }
-keep class com.lumamedien.polder.ui.navigation.Route { *; }
-keep class com.lumamedien.polder.ui.navigation.Route$* { *; }
# Firebase optional (ohne google-services.json)
-dontwarn com.google.firebase.**
