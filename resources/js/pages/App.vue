<template>
    <!-- Inside Discord the app fills the frame exactly: no page scroll. -->
    <div class="app safe-area flex flex-col" :class="[isDiscordActivity ? ['activity h-[100dvh] overflow-hidden', { minimal: isSmallLayout(discordLayoutMode) }] : 'min-h-screen', { quiet }]">
        <div class="bg-layer" :class="{ 'bg-layer-active': activeLayer === 'a' }" :style="{ backgroundImage: bgA }"></div>
        <div class="bg-layer" :class="{ 'bg-layer-active': activeLayer === 'b' }" :style="{ backgroundImage: bgB }"></div>
        <div class="background-overlay"></div>

        <!-- Rendered only once the Activity knows who is signed in, so guest
             data never flashes before the account's. -->
        <div v-if="!ready" class="main-content flex-1 flex flex-col items-center justify-center gap-4 text-white" role="status">
            <i class="fas fa-circle-notch fa-spin text-3xl text-white/70" aria-hidden="true"></i>
            <p class="text-sm text-white/70">Connecting to Discord…</p>
        </div>

        <template v-else>
        <div class="header quiet-fade hide-when-minimal">
            <Header @toggleStats="toggleStatsModal" @toggle-settings="toggleSettingsModal" @toggle-leaderboard="toggleLeaderboardModal" :auth="isAuthenticated" :notSynced="notSynced" :leaderboard="hasLeaderboard" />
        </div>

        <!-- In the Activity, scroll rather than cut off when the frame is too
             short; "safe" keeps the top reachable while centred. On the website,
             padding puts the time itself in the middle of the window (see
             centreTime). -->
        <main
            ref="mainRef"
            class="flex-1 flex flex-col items-center text-white main-content [justify-content:safe_center]"
            :class="{ 'overflow-y-auto py-2': isDiscordActivity }"
            :style="isDiscordActivity ? null : { paddingTop: `${timePadding.top}px`, paddingBottom: `${timePadding.bottom}px` }"
        >
            <Projects
                :projects="accountProjects"
                :settings="settings"
                :isAuthenticated="isAuthenticated"
                :panelOpen="showProjectsPanel"
                @closePanel="showProjectsPanel = false"
                @openPanel="showProjectsPanel = true"
            />
        </main>

        <!-- Real full screen, where the browser allows it. Not in the Activity,
             whose frame Discord can make full screen itself. -->
        <button
            v-if="canFullscreen && !subjectsNotice"
            @click="toggleFullscreen"
            :aria-label="isFullscreen ? 'Exit full screen' : 'Full screen'"
            :title="isFullscreen ? 'Exit full screen (F)' : 'Full screen (F)'"
            class="fullscreen-toggle quiet-fade fixed z-10 flex items-center gap-1.5 py-2 px-3 bg-white/10 text-white rounded-full hover:bg-white/20 transition"
        >
            <i :class="isFullscreen ? 'fas fa-compress' : 'fas fa-expand'" aria-hidden="true"></i>
            <span class="text-sm">{{ isFullscreen ? 'exit full screen' : 'full screen' }}</span>
        </button>

        <!-- The community server, in the corner the full screen button leaves. -->
        <DiscordInvite
            v-if="!subjectsNotice"
            round
            :url="discordInvite"
            :isNew="discordInviteNew"
            class="discord-corner quiet-fade hide-when-minimal fixed z-10"
        />

        <StatsModal v-if="showStatsModal" :isAuthenticated="isAuthenticated" @close="toggleStatsModal" />
        <LeaderboardModal v-if="showLeaderboardModal" :discordInvite="discordInvite" @close="toggleLeaderboardModal" />
        <SettingsModal v-if="showSettingsModal" :discordInvite="discordInvite" @close="toggleSettingsModal" @saved="handleSettingsSaved" />
        </template>
        <Toast />
    </div>
</template>

<script>
import { ref, computed, onMounted, onUnmounted, watch, nextTick } from 'vue';
import Header from '../components/Header.vue';
import Projects from '../components/Projects.vue';
import Footer from '../components/Footer.vue';
import StatsModal from '../components/StatsModal.vue';
import SettingsModal from '../components/SettingsModal.vue';
import LeaderboardModal from '../components/LeaderboardModal.vue';
import DiscordInvite from '../components/DiscordInvite.vue';
import Toast from '../components/Toast.vue';
import axios from 'axios';
import { countClick } from '../composables/clicks.js';
import { settingsCategories, isEnabled } from '../composables/settings.js';
import { useQuietWhileFocusing } from '../composables/focus.js';
import { startDiscordActivity, isDiscordActivity, isServerCall, discordSession, discordLayoutMode, isSmallLayout } from '../discord.js';
import { subjectsNotice, showSubjectsNotice } from '../composables/subjectsNotice.js';
import { statsHint, dismissStatsHint } from '../composables/statsHint.js';
import { SUBJECTS_NOTICE_KEY } from '../composables/localStats.js';

export default {
    components: {
        Header,
        Projects,
        Footer,
        StatsModal,
        SettingsModal,
        LeaderboardModal,
        DiscordInvite,
        Toast,
    },
    props: {
        projects: {
            type: Array,
            default: () => []
        },
        isAuthenticated: {
            type: Boolean,
            default: false
        },
        discordClientId: {
            type: String,
            default: null
        },
        // The community server's invite, or nothing to hide the links to it.
        discordInvite: {
            type: String,
            default: null
        },
        // Whether the community server is still new (see config/services.php).
        discordInviteNew: {
            type: Boolean,
            default: false
        },
        // Tell this account, once, that projects and notes became one field.
        subjectsNotice: {
            type: Boolean,
            default: false
        },
    },
    setup(props) {
        const showStatsModal = ref(false);
        const showSettingsModal = ref(false);
        const showLeaderboardModal = ref(false);
        const showProjectsPanel = ref(false);

        const backgroundImage = ref(localStorage.getItem('userBackground') || '');
        // In the Activity, the Discord sign-in decides which account is used.
        const ready = computed(() => discordSession.status !== 'connecting');
        const signedInWithDiscord = computed(() => discordSession.status === 'signed-in');
        const isAuthenticated = computed(() => props.isAuthenticated || signedInWithDiscord.value);
        const accountProjects = computed(() => signedInWithDiscord.value ? discordSession.projects : props.projects);
        // Only a server's call has one, and it lists accounts.
        const hasLeaderboard = computed(() => isServerCall && signedInWithDiscord.value && !discordSession.expired);
        const notSynced = computed(() => discordSession.expired || (discordSession.status === 'guest' && !props.isAuthenticated));
        const settings = ref({});

        // On the website, put the time in the middle of the window. Content is
        // centred below the header, so the header's height is mirrored as
        // bottom padding; and there is more under the time (controls, session
        // bar) than over it (tabs), so the difference is added on top. In a
        // window too short for both, the padding shares the room left so the
        // time gets as close to the middle as it can without the page
        // scrolling. Nothing measured depends on the padding, so measuring
        // again cannot loop.
        const mainRef = ref(null);
        const timePadding = ref({ top: 0, bottom: 0 });
        const centreTime = () => {
            const main = mainRef.value;
            const time = main?.querySelector('#timerDisplay');
            if (!time) return;
            const block = time.parentElement.getBoundingClientRect();
            const digits = time.getBoundingClientRect();
            const middle = (digits.top + digits.bottom) / 2;
            const above = middle - block.top;
            const below = block.bottom - middle;
            const headerSpace = main.offsetTop;
            const room = Math.max(0, window.innerHeight - headerSpace - block.height);
            let top = Math.max(0, below - above);
            let bottom = headerSpace;
            if (top + bottom > room) {
                top = Math.min(room, Math.max(0, window.innerHeight / 2 - headerSpace - above));
                bottom = room - top;
            }
            timePadding.value = { top, bottom };
        };
        let layoutObserver = null;
        watch(mainRef, async (main) => {
            layoutObserver?.disconnect();
            if (!main || isDiscordActivity) return;
            await nextTick();
            const time = main.querySelector('#timerDisplay');
            layoutObserver = new ResizeObserver(centreTime);
            layoutObserver.observe(main.previousElementSibling);
            if (time) layoutObserver.observe(time.parentElement);
            window.addEventListener('resize', centreTime);
            centreTime();
        });
        onUnmounted(() => {
            layoutObserver?.disconnect();
            window.removeEventListener('resize', centreTime);
        });

        const canFullscreen = !isDiscordActivity && document.fullscreenEnabled;
        const isFullscreen = ref(false);
        const toggleFullscreen = () => {
            if (document.fullscreenElement) document.exitFullscreen();
            else {
                countClick('fullscreen');
                document.documentElement.requestFullscreen().catch(() => {});
            }
        };
        const syncFullscreen = () => { isFullscreen.value = Boolean(document.fullscreenElement); };

        // F toggles full screen, unless typing or a window is open.
        const handleKeydown = (e) => {
            if (!canFullscreen || e.key.toLowerCase() !== 'f' || e.ctrlKey || e.metaKey || e.altKey) return;
            if (['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName)) return;
            if (showStatsModal.value || showSettingsModal.value || showLeaderboardModal.value || showProjectsPanel.value) return;
            e.preventDefault();
            toggleFullscreen();
        };
        onMounted(() => {
            document.addEventListener('keydown', handleKeydown);
            document.addEventListener('fullscreenchange', syncFullscreen);
        });
        onUnmounted(() => {
            document.removeEventListener('keydown', handleKeydown);
            document.removeEventListener('fullscreenchange', syncFullscreen);
        });

        // Hide everything but the time while focusing, unless turned off or a
        // window is open.
        const quiet = useQuietWhileFocusing({
            enabled: computed(() => isEnabled(settings.value?.timers?.settings?.hide_controls_while_focusing ?? true)),
            blocked: computed(() => showStatsModal.value || showSettingsModal.value || showLeaderboardModal.value || showProjectsPanel.value || statsHint.value !== null),
        });

        const initialBg = backgroundImage.value ? `url(${backgroundImage.value})` : '';
        const bgA = ref(initialBg);
        const bgB = ref('');
        const activeLayer = ref('a');

        const fetchSettings = async () => {
            try {
                const response = await axios.get('/user-settings');
                const rawData = response.data;
                settingsCategories.value = rawData;

                const transformedData = Array.from(rawData).reduce((acc, category) => {
                    acc[category.name.toLowerCase()] = {
                        icon: category.icon,
                        settings: Array.from(category.settings).reduce((settingAcc, setting) => {
                            settingAcc[setting.key.toLowerCase()] = setting.value;
                            return settingAcc;
                        }, {})
                    };
                    return acc;
                }, {});

                settings.value = transformedData;
                localStorage.setItem('settings', JSON.stringify(transformedData));
            } catch (error) {
                console.error('Error fetching settings:', error);
            }
        };

        const fetchBackgroundImage = async () => {
            try {
                const response = await axios.get('/background');
                backgroundImage.value = getBackgroundImage(response.data);
                localStorage.setItem('userBackground', backgroundImage.value);
            } catch (error) {
                console.error('Error fetching background:', error);
            }
        };

        const getBackgroundImage = (theme) => {
            const formattedTheme = theme.toLowerCase().replace(/ /g, '_');
            return `images/backgrounds/${formattedTheme}.webp`;
        };

        const loadSettingsFromStorage = () => {
            const storedSettings = localStorage.getItem('settings');
            if (storedSettings) {
                try {
                    settings.value = JSON.parse(storedSettings);
                } catch (error) {
                    console.error('Error parsing stored settings:', error);
                    settings.value = {};
                }
            }
        };

        // Opening, not closing, is what is counted.
        const toggleStatsModal = () => {
            showStatsModal.value = !showStatsModal.value;
            if (showStatsModal.value) countClick('stats');
            dismissStatsHint();
        };

        const toggleLeaderboardModal = () => {
            showLeaderboardModal.value = !showLeaderboardModal.value;
            if (showLeaderboardModal.value) countClick('leaderboard');
            if (showLeaderboardModal.value && discordSession.leaderboardNew) {
                discordSession.leaderboardNew = false;
                axios.post('/leaderboard/seen').catch((error) => console.warn('Could not mark the leaderboard as seen.', error));
            }
        };

        const toggleSettingsModal = () => {
            showSettingsModal.value = !showSettingsModal.value;
            if (showSettingsModal.value) countClick('settings');
        };

        const handleSettingsSaved = async () => {
            await Promise.all([fetchSettings(), fetchBackgroundImage()]);
        };

        // Fade to the new background only once it is loaded and decoded:
        // otherwise the fade shows the bare overlay, and the image pops in.
        const preload = (url) => {
            const image = new Image();
            image.src = url;
            return image.decode().catch(() => {});
        };

        let latestBackground = null;
        watch(backgroundImage, async (newValue) => {
            localStorage.setItem('userBackground', newValue);
            latestBackground = newValue;
            if (newValue) await preload(newValue);
            // Picked another one meanwhile: that one fades in instead.
            if (latestBackground !== newValue) return;
            const newUrl = newValue ? `url(${newValue})` : '';
            if (activeLayer.value === 'a') {
                bgB.value = newUrl;
                activeLayer.value = 'b';
            } else {
                bgA.value = newUrl;
                activeLayer.value = 'a';
            }
        });


        loadSettingsFromStorage();

        // Settings depend on the account, so the Activity loads them after sign-in.
        const loadAccountData = () => Promise.all([fetchSettings(), fetchBackgroundImage()]);
        // Accounts and devices that had projects or notes are told, once.
        const tellSubjectsMerged = () => {
            let show;
            let dismiss;
            if (isAuthenticated.value) {
                show = signedInWithDiscord.value ? discordSession.subjectsNotice : props.subjectsNotice;
                dismiss = () => axios.post('/subjects-notice/dismiss').catch(() => {});
            } else {
                try { show = localStorage.getItem(SUBJECTS_NOTICE_KEY) === '1'; } catch { show = false; }
                dismiss = () => { try { localStorage.removeItem(SUBJECTS_NOTICE_KEY); } catch { /* shown again */ } };
            }
            if (show) showSubjectsNotice(dismiss);
        };

        onMounted(async () => {
            countClick('app_open');
            await startDiscordActivity(props.discordClientId);
            loadAccountData();
            tellSubjectsMerged();
        });

        return {
            // The notice under the field would run under the full-screen
            // button on a phone: it waits until the notice is read.
            subjectsNotice,
            showStatsModal,
            showSettingsModal,
            toggleStatsModal,
            toggleSettingsModal,
            showLeaderboardModal,
            toggleLeaderboardModal,
            hasLeaderboard,
            handleSettingsSaved,
            bgA,
            bgB,
            activeLayer,
            settings,
            isAuthenticated,
            accountProjects,
            ready,
            notSynced,
            quiet,
            mainRef,
            timePadding,
            canFullscreen,
            isFullscreen,
            toggleFullscreen,
            showProjectsPanel,
            isDiscordActivity,
            discordLayoutMode,
            isSmallLayout,
        };
    },
};
</script>

<style>
.app {
    position: relative;
}

.bg-layer {
    position: fixed;
    inset: 0;
    background-size: cover;
    background-position: center;
    background-repeat: no-repeat;
    opacity: 0;
    transition: opacity 0.8s ease-in-out;
    z-index: 0;
}

.bg-layer-active {
    opacity: 1;
}

.background-overlay {
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, 0.5);
    z-index: 1;
    transition: background 0.8s ease;
}

/*
 * Quiet while focusing: the controls marked quiet-fade fade out, and the
 * cursor hides, until the user moves, taps or types.
 */
.quiet-fade {
    transition: opacity 0.6s ease;
}

.app.quiet .quiet-fade {
    opacity: 0;
    pointer-events: none;
}

.app.quiet {
    cursor: none;
}

@media (prefers-reduced-motion: reduce) {
    .quiet-fade {
        transition: none;
    }
}

/*
 * Picture-in-picture and grid tiles in a Discord call: show only the timer
 * and its controls. The height query is a fallback for clients that don't
 * report the layout mode.
 */
.show-when-minimal {
    display: none;
}

.app.activity.minimal .hide-when-minimal {
    display: none;
}

.app.activity.minimal .show-when-minimal {
    display: block;
}

.app.activity.minimal .timer-fluid {
    font-size: clamp(2.5rem, min(30vw, 42vh), 8rem);
}

@media (max-height: 300px) {
    .app.activity .hide-when-minimal {
        display: none;
    }

    .app.activity .show-when-minimal {
        display: block;
    }

    .app.activity .timer-fluid {
        font-size: clamp(2.5rem, min(30vw, 42vh), 8rem);
    }
}

.fullscreen-toggle {
    bottom: calc(1.5rem + var(--saib));
    right: calc(1.5rem + var(--sair));
}

.discord-corner {
    bottom: calc(1.5rem + var(--saib));
    left: calc(1.5rem + var(--sail));
}

/* As close to the edge as the header's buttons, in the Activity's frame. */
.app.activity .discord-corner {
    bottom: calc(0.75rem + var(--saib));
    left: calc(0.75rem + var(--sail));
}

.main-content {
    position: relative;
    z-index: 2;
    min-height: 0;
}

.footer {
    position: relative;
    z-index: 2;
}

/* Over the timer: the hint under the stats button overlaps it, and must
   take the clicks. */
.header {
    position: relative;
    z-index: 3;
}
</style>
