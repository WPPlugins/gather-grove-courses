=== Gather Grove Courses ===
Contributors: gturtle108
Tags: lms, online courses, e-learning, lessons, elementor
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.57.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Online courses for your studio: build modules and lessons, and give members a calm player that remembers their progress.

== Description ==

Gather Grove Courses turns your WordPress site into a home for self-paced learning. You build a course from modules and lessons, and your members work through it in a clean, focused lesson player that keeps their place.

What you get:

* **A drag-and-drop course builder.** Course → Module → Lesson, reordered by dragging. Each lesson is a stack of blocks you arrange in any order: text (written in the familiar WordPress editor or in Markdown), video, audio, image gallery, downloadable file, a list of materials, an embedded form, spacers and dividers.
* **A lesson player your members will like.** Lesson navigation, a progress ring, "Mark complete", a "pick up where you left off" resume point, and a native video and audio player with speed control.
* **Watch-to-complete, done fairly.** For video and audio you host yourself, a lesson can complete on its own once a member has actually watched enough of it. Skipping ahead does not count, and watch progress follows the member's account from phone to laptop.
* **Prerequisites.** Lock a module until the one before it is finished, or a course until another course is complete.
* **Enroll members your way.** Switch on open enrollment and logged-in members enroll themselves from the course page with one click, or add and remove people yourself from the course builder. Selling through Gather Grove Booking and applications through Gather Grove Forms are there too when you want them.
* **Free preview lessons.** Mark any lesson as a preview and anyone can watch it, enrolled or not.
* **A Resource Library.** A Resources tab in the player lists every download in one place: course-wide sections you curate (a syllabus, a welcome pack) plus the files attached to each lesson.
* **My Courses.** The `[gather_grove_courses_library]` shortcode gives each member a page of their courses with progress, and a one-click "Starter pages" button builds a ready-made Classroom page for you.
* **Preview as a member.** See any lesson exactly as an enrolled member would before you publish it.
* **Fonts per course.** Pick the heading and body fonts the player uses, from your Elementor Global Fonts, a curated list of fonts bundled with the plugin (nothing is loaded from a font service), or the reader's system fonts.
* **Your words.** Call your courses "Programs" or your members "Students": the words members read follow your studio's wording.
* **Media Library awareness.** Open any file in the Media Library to see which lessons use it, and get a clear warning before deleting one that a lesson still needs.
* **Elementor support.** A Course Card widget and dynamic tags (title, description, image, lesson count, progress and more) for designing course pages and loop grids. With Elementor Pro, the Starter pages button also builds Theme Builder templates for your course pages.
* **LearnDash migrator.** Move your courses, lessons, students and their progress across from LearnDash, with a dry run first so you can see exactly what will happen.
* **Privacy tools.** Watch progress is included in WordPress's Export Personal Data and Erase Personal Data tools.
* **On-brand.** Styles are driven by CSS custom properties, so the player follows your site's palette.

= Part of the Gather Grove suite =

Gather Grove Courses is one part of Gather Grove, a family of plugins for running and growing a creative business on your own WordPress site. The plugins share one admin, one list of people, and one look:

* **Gather Grove Booking** — classes, appointments and events, with online payment. Sell course access through Booking's checkout, and a purchase enrolls the member automatically.
* **Gather Grove Forms** — forms and applications. Embed a form in a lesson, or require an approved application before someone can enroll.
* **Gather Grove Communities** — private member spaces. Members can share a lesson note with the group and discuss it there.
* **Gather Grove Pulse** — email broadcasts, automated sequences and a contact list that knows who booked, joined or enrolled.
* **Gather Grove Companion** — an AI assistant for your admin, and a chat helper for your visitors.

Learn more at [gathergrove.io](https://gathergrove.io/).

= Free and Professional =

Everything listed above is free, and stays free. The free plugin has no locked features, never expires, and is not a trial.

**Gather Grove Courses Professional** is a separate plugin, available from gathergrove.io, for studios that run cohorts and assessments. It adds:

* Quizzes with seven question types, including listening and ABX questions with a blind mode, automatic grading and an essay grading queue
* Completion certificates with public verification links
* Cohorts, with a roster you manage from the course builder
* Drip release by calendar, enrollment date or live-class attendance
* Live-class attendance that completes the matching lesson, with Gather Grove Booking
* The full set of Elementor widgets, including Course Catalog, Curriculum and Progress Ring
* Interactive lesson blocks: flashcards, a hotspot image, a before-and-after compare and step-by-step guides, with each student's progress saved to their account

Compare every feature at [gathergrove.io/docs/pricing](https://gathergrove.io/docs/pricing/).

== Installation ==

1. Install Gather Grove Courses from the Plugins screen, or upload the `gather-grove-courses` directory to `/wp-content/plugins/`.
2. Activate it through the Plugins screen.
3. Open Gather Grove Courses in the admin sidebar and add your first course, then build its modules and lessons in the course builder.
4. Under Gather Grove Courses &rarr; Settings, press "Create starter pages" to build a Classroom page where members find their courses.

== Frequently Asked Questions ==

= Where is my course data kept? =

In your own WordPress database. Courses are a WordPress post type, and lessons, progress and watch state live in tables belonging to this plugin. Nothing is sent to our servers.

= How do members get access to a course? =

Turn on "Open enrollment" in a course's settings and logged-in members can enroll themselves from the course page, or add people yourself from the Members panel in the course builder. A member is also enrolled when they buy the course through Gather Grove Booking's checkout, when their application is approved in Gather Grove Forms, or when you import them from LearnDash. Preview lessons are open to everyone.

= Do I need the other Gather Grove plugins? =

No. Courses is complete on its own: build courses, and enroll members through open enrollment or the course builder's Members panel. The other plugins are there if your studio grows into them — Booking to sell courses, Forms to take applications.

= Do I need Elementor? =

No. The lesson player, the builder and the My Courses page all work with any theme. Elementor adds a Course Card widget and dynamic tags; Elementor Pro adds Theme Builder templates.

= What happens to my courses if I delete the plugin? =

Nothing, by default. Deleting the plugin leaves your courses, lessons and progress in place, so reinstalling restores them. To remove that data too, turn on the switch in the General card under Gather Grove Courses &rarr; Settings before you delete the plugin.

= Can I move from LearnDash? =

Yes. Gather Grove Courses &rarr; Import scans your LearnDash courses, shows you a dry run, and then imports curriculum, students and their progress one course at a time.

= Does it change anything about my site's login or security? =

Two small protections are on by default, shared by every Gather Grove plugin. Visitors who are not logged in can no longer read your site's list of account names (WordPress normally publishes it at /wp-json/wp/v2/users and through ?author= links). And after 10 failed logins from one address in 15 minutes, that address has to wait before trying again. Logged-in editors are not affected, and sites behind Cloudflare are recognised automatically. If you already use a security plugin, or need the public account list, return false from the `gather_grove/security/throttle_logins` or `gather_grove/security/hide_user_list` filter to turn either off.

== External services ==

This plugin can connect to the following services. None of them is contacted unless you use the feature that needs it.

**YouTube, Vimeo and other oEmbed providers** — when you paste a YouTube, Vimeo or other video link into a lesson, WordPress's oEmbed system asks that provider for the embed code, and the provider's player then loads from its own servers when a member opens the lesson. The member's browser connects to the provider, which receives their IP address and whatever the provider's player collects.
YouTube terms of service: https://www.youtube.com/t/terms
Google privacy policy: https://policies.google.com/privacy
Vimeo terms of service: https://vimeo.com/terms
Vimeo privacy policy: https://vimeo.com/privacy

**Postmark** — used to send your site's email through your own Postmark account, only after you connect one under Gather Grove &rarr; Settings &rarr; Email delivery. When connected, your server sends Postmark your key, your sending domain (to register it and check its DNS records), and each email it is asked to send: sender, recipients, subject, body and any attachments. If you also switch on "Send all your site's email through Postmark", every email your site sends goes this way. Postmark then posts delivery, bounce, open, click, spam-complaint and unsubscribe reports back to a secret address on your site. Nothing is sent unless you connect an account.
Terms of service: https://postmarkapp.com/terms-of-service
Privacy policy: https://postmarkapp.com/privacy-policy

**Web push services (Google, Mozilla, Apple, Microsoft)** — when a member turns on phone notifications, their browser registers with its own push service, and your site sends each notification to that service for delivery. The notification carries a short title and a link. The push service receives it with the member's browser subscription address, and with your site's admin email address, which the web push standard requires as a contact for the sending site. Nothing is sent unless a member turns notifications on.
Google privacy policy: https://policies.google.com/privacy
Mozilla privacy policy: https://www.mozilla.org/privacy/
Apple privacy policy: https://www.apple.com/legal/privacy/
Microsoft privacy statement: https://privacy.microsoft.com/privacystatement

== Screenshots ==

1. The course builder — modules and lessons on the left, the selected lesson's content, format and duration on the right.
2. The lesson player as a member sees it: a progress ring, the course outline with completed lessons ticked, and Mark complete.
3. A member's classroom — every course they're in, with progress and a Continue button.
4. Members — everyone enrolled in a course, with add-by-name-or-email search and one-click remove.
5. A course's settings, including Open enrollment: let logged-in members enroll themselves for free.
6. What a visitor sees on an open-enrollment course: the outline with locked lessons and an Enroll now button.

== Changelog ==

= 1.57.1 =
* Fixed: a student who is already in a course that needs an application can now buy another package for the same course (a balance payment, for example). Before, they were turned away for having no application on file.

= 1.57.0 =
* For developers: other Gather Grove plugins can now ask how far a cohort has got through its course, as one figure for the whole group.

= 1.56.0 =
* Developers: new `gather_grove/courses/self_enroll_allowed` filter (final say on self-enrolling in an open course) and `gather_grove/courses/locked_cta_html` filter (replace the locked course page's call to action).

= 1.55.0 =
* New: a live lesson now shows its session's date and time, and a member booked on an online session gets a Join live lesson button inside the lesson, until the session ends. Before, the join link was only in emails and on the account page.

= 1.54.0 =
* Improved: updated the shared Gather Grove library that all the Gather Grove plugins use.

= 1.53.0 =
* Security: files used in lessons (videos, audio, PDFs) no longer show up in WordPress's public media list or on their attachment pages for visitors and members. People who manage media or courses still see them, and members still play them in the lesson as before.
* Security: a free-preview lesson in a module set back to draft no longer opens for visitors from a saved link.
* Security: a reflection can't be saved on a lesson that isn't open yet (not released, prerequisite not met, or in a drafted module).

= 1.52.1 =
* Fixed: lessons in a module you have set back to draft stay closed. Before, a member could still open one from a saved link.

= 1.52.0 =
* New: practice audio cards. Give an audio block cover art, a title, a teacher line and a short description, and members see it as a card: square cover, title, who is teaching, the player and the description. Audio without these fields looks exactly as before.
* New: back 15 and forward 15 second buttons on every audio and video player.
* New: a Continue strip in the member library. With two or more courses under way, each one shows its next lesson ("Lesson 4 · Breath of fire") with a Continue button. With one course, its card names the next lesson instead.
* New: for members in a cohort with a dated schedule, the library and the Next Lesson Hero widget show where the cohort is, for example "Your cohort is currently at Lesson 6".
* New: lesson thumbnails. Turn on Course settings › Lesson list › With thumbnails and the course menu and the Curriculum widget show a picture beside each lesson: the lesson's own image if you add one, otherwise its first video's poster. Off by default, so long courses keep the compact list.

= 1.51.1 =
* Improved: the course menu opens only the section you're in; the others show their title and lesson count and open with a click.
* Improved: every lesson's header now says where it sits, for example "Welcome & Foundations · Lesson 2 of 5", in place of a "Today's practice" label that only appeared sometimes.
* Fixed: download buttons turned solid black when hovered on dark brand colours.

= 1.51.0 =
* New: a clearer lesson page. The course sidebar is its own panel, the lesson title sits in a header band, each video and its "Mark done" tick are one card, back-to-back Materials show as one card with a row of download buttons, and Reflections and the Previous/Next links each get their own space. Lesson text stays on your page colour; everything takes your brand colours.
* New: the end of a lesson asks "Finished this lesson?" with a large Mark complete button. Once it's done, the bar says "Lesson complete", names the next lesson, and offers a Next lesson button.
* New: "Add missing posters" in the course builder fills in a still image for every self-hosted video in a lesson that doesn't have one yet, skipping the black first frame of a fade-in. Save the lesson to keep them.
* Improved: the lesson list in the sidebar scrolls on its own, keeps the progress ring and tabs in view, and opens scrolled to the lesson you're on.
* Fixed: on some themes (Hello Elementor with a site kit) the lesson menu was underlined, the selected Lessons tab was hard to read, and lesson buttons picked up the theme's pink outline. The player now keeps its own styling on any theme.
* Fixed: on phones the lesson page could run a few pixels wider than the screen, and a video's control bar could be cut off.

= 1.50.0 =
* New: video check-offs. In a lesson with several videos, members can tick each one off as they finish it, see "3 of 8 videos done" under the lesson title and "3/8" beside the lesson in the course menu, and watch their progress percentage move with every tick instead of only when the whole lesson is done. Ticking the last video completes the lesson. Turn it on per course under Course settings → Video check-offs: "Each video", or "Each video and audio" for courses that use audio as practices too. Off by default. A tick never gets past a watch requirement, an activity or a quiz; the lesson completes the way it always has once those are done. Ticks follow the member's account, are covered by Tools → Export / Erase Personal Data, and are removed with their lesson.

= 1.49.1 =
* Fixed: a site running Courses alongside other Gather Grove plugins could stop with a "critical error" on every page when Courses carried the newest shared core. Includes Gather Grove core 0.89.0, which prevents it.

= 1.49.0 =
* Changed: includes Gather Grove core 0.88.0. Every marketing email carries your studio's postal address (set it under Settings → Email delivery → Marketing email details), email always goes out from your verified sending address, and Tools → Export / Erase Personal Data now covers all of Gather Grove.

= 1.48.5 =
* Updated: Gather Grove's shared screens — member bar, emails, media player — now follow your site language; Italian included.

= 1.48.4 =
* Fix: a member who bought the same course pack twice and had one of them refunded lost the course, even though the other purchase was still paid for. Now, when a purchase is refunded, cancelled or expires, Courses takes back only what that purchase gave, and only once nothing else the member holds still includes the course — another purchase of the same pack, or a different pack that includes it. Your course's refund setting (remove access and keep progress, remove access and progress, or keep access) still decides what happens when it does. All-access purchases work the same way. Needs Gather Grove Booking 1.249.0 or later; with an older Booking, refunds work as before.

= 1.48.3 =
* Updated: the shared Gather Grove core to 0.81.0. On a copy of your site — a staging or local copy, or the site moved to a new address — Gather Grove's scheduled jobs (emails, syncs, renewals) wait until you confirm in wp-admin that it is the live site, so a copy never does the live site's work twice. If the site's security keys change, a notice lists what to reconnect.

= 1.48.2 =
* Maintenance: the merge check's count of courses a member teaches no longer asks WordPress to skip query filters. No visible change.

= 1.48.1 =
* Fix: members whose only role is Gather Grove Client (the role Gather Grove Booking gives the clients it creates or imports) could open their lessons but not mark them complete, submit a quiz, save their place in a video or write a lesson note. They now can. Gather Grove Instructors can too, in courses they are enrolled in. Existing sites are fixed by the update itself, and if Booking is installed after Courses its roles are picked up straight away.

= 1.48.0 =
* New: when Gather Grove Pulse is asked to merge two member accounts, Courses says whether the account that would be deleted has anything in Courses: enrollments, cohort places, lesson progress, quiz attempts, certificates, all-access library access, lesson notes, saved watch progress, an approved application, or a course they teach. If it does, the merge is stopped, and when the other account has nothing in Courses, Pulse suggests merging the other way round so nothing is lost. Courses never moves or changes anything when asked.

= 1.47.1 =
* Maintenance: updated a bundled library.

= 1.47.0 =
* New: the course builder's Members panel has a Removed list. It shows everyone taken out of a course, by hand or by a refund, and a Restore button brings them back with their progress.
* New: Gather Grove Courses → Members opens each course's Members panel without the rest of the builder. Staff whose role can manage enrollments but not edit courses land there, so they can manage people without access to lessons or settings.

= 1.46.0 =
* The video and audio player now lives in the shared Gather Grove core, so every Gather Grove plugin and any page can use it. Put a video or audio file on any page with [gather_grove_video url="…"] or [gather_grove_audio url="…"]. Lessons play exactly as before: speed, keyboard controls, resume where you left off and "watch to the end" all work as they did.
* Updated the shared Gather Grove core to 0.74.0. See /docs/courses/the-lesson-player/.

= 1.45.0 =
* New: the builder measures the loudness of each clip in a listening or ABX question and warns when the clips differ by more than 0.5 LU, so nobody can pick "the louder one". It never changes your audio.
* New: an interactive block now has a live Preview under its settings in the course builder, which updates as you edit.
* Updated the shared Gather Grove core to 0.73.0, which adds an Interactive block for the block editor and an Interactive widget for Elementor, so the same activities work on any page. See /docs/courses/interactive-blocks/.

= 1.44.0 =

= 1.43.0 =
* Updated the shared Gather Grove core to 0.72.0.

= 1.42.0 =
* New: every way to buy a course now offers a promo code. With Gather Grove Booking's matching update, the link in the "you're approved" email and any button you built with the "Course: Enrol URL" dynamic tag open a short "Review and pay" page first, where the buyer can enter a code, use their studio credit or a gift card, or pick a payment plan. The Enroll / Buy buttons that show the "Have a promo code?" box still go straight to payment. Without Booking's update, nothing changes.

= 1.41.0 =
* New: buyers can use a promo code on a course. With Gather Grove Booking's matching update, a small "Have a promo code?" link now appears under the Enroll / Buy button on the course page, the Enroll/Buy widget and each Course Catalog card. The buyer types the code, presses Apply, and sees the old price crossed out with the new total before they pay. If a code doesn't work, the reason shows right there. Codes don't apply to payment plans, which hasn't changed. Without Booking's update, nothing on your pages changes.

= 1.40.3 =
* The WordPress Dashboard widget's styles now apply only inside the widget, and the app install prompt, push notification button and offline page now load their scripts and styles the standard WordPress way.
* Fixed: re-saving your Postmark key for the same server no longer switches site email off.

= 1.40.2 =
* Updated the shared Gather Grove core to 0.70.0, so the whole suite runs the same version.

= 1.40.1 =
* Fixed: course pages work straight after the plugin is activated on a new site. Before, a course's address showed "Page not found" until you re-saved Settings → Permalinks.
* Fixed: Courses' built-in Markdown converter no longer clashes with another plugin that ships its own copy of the same library.
* Improved: an automated check now confirms that everything which changes your site's data requires both a valid security token and the right permission.

= 1.40.0 =
* New: Gather Grove Booking's Studio Director role (Booking 1.198.0) can build and run courses, the same as a Gather Grove Manager.

= 1.39.1 =
* Fixed: on block themes (such as Twenty Twenty-Five) course pages no longer show an empty "Written by" line or a list of blog posts. Courses get their own page and catalogue templates; your theme's own course template still takes priority.
* Fixed: removed the unused "Status" field from the course settings box. WordPress's Publish box decides whether a course is visible.
* Fixed: a page using the certificates shortcode no longer shows the raw shortcode when certificates are not available.
* Fixed: a Resource Library save that doesn't come from the course builder in the expected format is now refused, instead of emptying the course's library.
* Improved: classroom cards show each course's featured image, with a simple placeholder when there is none.
* Improved: the builder's Members and Resource library panels start collapsed, show a count, and remember whether you opened them — the course outline is now at the top.

= 1.39.0 =
* Changed: WordPress 6.9 or later is now required.
* Changed: the two shortcodes have new names — `[gg_courses_library]` is now `[gather_grove_courses_library]`, and `[gg_courses_certificates]` is now `[gather_grove_courses_certificates]`. Pages and Elementor layouts that use the old names are updated automatically the first time the site loads after the update; you don't need to edit anything.
* Changed: lesson and certificate-verification links use new parameter names. Old links (in emails, bookmarks or printed certificates) keep working and forward to the new address.
* Changed: settings are carried across to their new names automatically on update. If a LearnDash import is running while you update, start that import again afterwards.
* New: enroll members without Gather Grove Booking or Forms. Turn on open enrollment in a course's settings and logged-in members can enroll themselves from the course page; visitors who aren't logged in are asked to log in first. Course prerequisites still apply.
* New: a Members panel in the course builder. See who is enrolled, find anyone on your site by name or email and add them, or remove someone (their progress is kept).
* New: a General card under Settings with the "delete my data when the plugin is deleted" switch. It is off unless you turn it on.
* Fixed: a member who was refunded or removed could not be enrolled again by a new purchase or approval. Buying the course again (or being approved again) now re-enrolls them, and so do open enrollment and the Members panel. Before, the second enrollment failed silently and the member paid without getting access.

= 1.38.0 =
* New: the Media Library shows which lessons use a file. Open any video, audio file or image and a "Used in lessons" box lists each course and lesson it appears in, with a link to the course builder. Deleting a file that a lesson uses now names those lessons before you confirm.
* Changed: when a file is too big to upload, the message now says it is over the per-file limit, and suggests compressing it or adding it as a YouTube or Vimeo link.

= 1.37.0 =
* Changed: a lesson can now hold up to 150 blocks (was 40).

= 1.36.2 =
* Fixed: after marking a lesson complete, the "N of M lessons complete" line under the progress ring now updates straight away.

= 1.36.1 =
* Fixed: activating the plugin on a MySQL site no longer writes two harmless "database error" lines to the debug log.

= 1.36.0 =
* New: "Courses you teach" in My Courses. A course's instructor now finds it in their My Courses list, marked "You teach this", with every lesson unlocked. Nothing they do there is recorded as progress.
* New: "Also show in Resources" for lesson videos, audio and files, so members can come back to them from the course's Resources tab.
* Fixed: a course whose only lesson downloads were single File blocks now shows its Resources tab.

= 1.35.0 =
* Improved: renamed words read correctly mid-sentence, including "a" or "an" before them.

= 1.34.0 =
* New: your studio's own words for course, module, lesson and member are used everywhere a member looks.
* New: rename the "Learning" tab on the member account page.
* New: watch progress follows the member's account, so a video picks up where they left off on any device.

= 1.33.0 =
* Fixed: new video and audio blocks are no longer watch-gated unless you turn it on, and watch-gating now only applies to media you host yourself.
