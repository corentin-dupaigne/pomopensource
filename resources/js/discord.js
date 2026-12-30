import axios from 'axios';
import { reactive, ref, watch } from 'vue';
import { useToast } from './composables/toast.js';

// Discord launches Activities with these query parameters, and the SDK
// refuses to start without them.
const params = new URLSearchParams(window.location.search);
export const isDiscordActivity = ['frame_id', 'instance_id', 'platform'].every((key) => params.has(key));

// Identifies this run of the Activity, shared by everyone in the call.
export const discordInstanceId = isDiscordActivity ? params.get('instance_id') : null;

// A call in a server's voice channel, as opposed to a private call: Discord
// writes the server into the instance ID (see ActivityLaunch::placeOf).
export const isServerCall = /-gc-\d+-\d+$/.test(discordInstanceId ?? '');

// Give up waiting for Discord after this long and continue as a guest.
const SIGN_IN_TIMEOUT_MS = 20000;

let sdk = null;

// Discord's layout for the Activity: 0 focused, 1 picture-in-picture,
// 2 grid tile in the call. The app shows only the timer in the small ones.
export const discordLayoutMode = ref(0);
const SMALL_LAYOUTS = [1, 2];
export const isSmallLayout = (mode) => SMALL_LAYOUTS.includes(mode);

// Not awaited by sign-in: the list is a nicety, never a reason to fail.
async function watchParticipants() {
    try {
        const update = ({ participants }) => { discordSession.participants = participants; };
        update(await sdk.commands.getInstanceConnectedParticipants());
        await sdk.subscribe('ACTIVITY_INSTANCE_PARTICIPANTS_UPDATE', update);
    } catch (error) {
        console.warn('Could not list who is in the Activity.', error);
    }
}

// async so that even a synchronous throw becomes a rejection the caller ignores.
const watchLayoutMode = async () => sdk.subscribe('ACTIVITY_LAYOUT_MODE_UPDATE', ({ layout_mode }) => {
    discordLayoutMode.value = layout_mode;
});
let authenticated = false;
let pendingPresence = null;

/**
 * Sign-in state of the Activity:
 * - connecting: talking to Discord, the app shows a loading screen
 * - signed-in: the session cookie works, data is saved to the account
 * - guest: sign-in failed or the browser dropped the session cookie, so
 *   data only lives on this device
 * Outside Discord it stays 'off'.
 */
export const discordSession = reactive({
    status: isDiscordActivity ? 'connecting' : 'off',
    // The Discord user (id, username, global_name, avatar) once authenticated.
    user: null,
    // Everyone with the Activity open in this call, this user included.
    participants: [],
    projects: [],
    // Whether to tell this account that projects and notes became one field.
    subjectsNotice: false,
    // Whether this account never opened a leaderboard: its icon says "new".
    leaderboardNew: false,
    // Set when the account's session expires after signing in.
    expired: false,
});

// Discord's CDN is another origin, which the Activity's proxy only reaches
// through a URL mapping: /discord-cdn -> cdn.discordapp.com (see README).
const DISCORD_CDN = '/discord-cdn';

// Discord's CDN only serves some sizes (72, for one, is refused): ask for
// the power of two at or above the one wanted, between 16 and 4096.
const cdnSize = (size) => Math.min(4096, Math.max(16, 2 ** Math.ceil(Math.log2(size))));

export function discordAvatarUrl(user, size = 64) {
    if (user.avatar) return `${DISCORD_CDN}/avatars/${user.id}/${user.avatar}.png?size=${cdnSize(size)}`;
    // Default avatars, as Discord picks them for accounts without discriminators.
    const index = Number((BigInt(user.id) >> 22n) % 6n);
    return `${DISCORD_CDN}/embed/avatars/${index}.png`;
}

export const discordDisplayName = (user) => user.global_name || user.username;

/**
 * Connect to the Discord client and sign the user in with their Discord
 * account. Outside Discord, or if anything fails, the app keeps working in
 * guest mode.
 */
export async function startDiscordActivity(clientId) {
    if (!isDiscordActivity) return;
    if (!clientId) {
        discordSession.status = 'guest';
        return;
    }

    const timeout = setTimeout(() => {
        if (discordSession.status !== 'connecting') return;
        console.warn('Discord sign-in timed out; continuing as a guest.');
        discordSession.status = 'guest';
    }, SIGN_IN_TIMEOUT_MS);

    try {
        discordSession.status = await signIn(clientId);
    } catch (error) {
        console.warn('Discord Activity setup failed; continuing as a guest.', error);
        discordSession.status = 'guest';
    } finally {
        clearTimeout(timeout);
    }
    flushPresence();
}

async function signIn(clientId) {
    // Loaded on demand so regular visitors don't download the SDK.
    const { DiscordSDK } = await import('@discord/embedded-app-sdk');
    sdk = new DiscordSDK(clientId);
    await sdk.ready();
    // Not awaited: sign-in must not wait on it. Some clients only allow
    // it after authentication, so it is retried below if it failed.
    let layoutWatched = false;
    watchLayoutMode().then(() => { layoutWatched = true; }, () => {});

    const { code } = await sdk.commands.authorize({
        client_id: clientId,
        response_type: 'code',
        state: '',
        prompt: 'none',
        scope: ['identify', 'rpc.activities.write'],
    });

    const { data } = await axios.post('/discord/token', { code });
    const auth = await sdk.commands.authenticate({ access_token: data.access_token });
    authenticated = true;
    discordSession.user = auth.user;
    watchParticipants();
    if (!layoutWatched) await watchLayoutMode().catch(() => {});

    // The response set the session cookie, and the next requests use it
    // without a page reload. Check it came back: browsers may block cookies
    // in Discord's iframe, and the user must then know nothing is synced.
    const { data: session } = await axios.get('/discord/session');
    if (!session.authenticated) {
        console.warn('Discord sign-in did not persist; continuing as a guest.');
        return 'guest';
    }
    // An imported name the account already had comes back as that subject.
    const imported = (await importGuestProjects()).filter((p) => !data.projects.some((own) => own.id === p.id));
    discordSession.projects = [...data.projects, ...imported];
    discordSession.subjectsNotice = Boolean(data.subjects_notice);
    discordSession.leaderboardNew = Boolean(data.leaderboard_new);
    watchForExpiredSession();
    return 'signed-in';
}

// Same key as Projects uses for guests.
const GUEST_PROJECTS_KEY = 'localProjects';

/**
 * Move projects made as a guest on this device (e.g. while sign-in failed
 * on an earlier launch) into the account, one project at a time so a
 * failure leaves the rest to import next time.
 */
async function importGuestProjects() {
    let remaining;
    try {
        remaining = JSON.parse(localStorage.getItem(GUEST_PROJECTS_KEY) || '[]');
    } catch {
        return [];
    }

    const imported = [];
    try {
        while (remaining.length > 0) {
            const guest = remaining[0];
            // One removed from the suggestions is not brought back.
            if (!guest.removed) {
                const { data: project } = await axios.post('/projects', { name: guest.name });
                imported.push(project);
            }
            remaining.shift();
            localStorage.setItem(GUEST_PROJECTS_KEY, JSON.stringify(remaining));
        }
        localStorage.removeItem(GUEST_PROJECTS_KEY);
    } catch (error) {
        console.warn('Could not import every guest project; the rest stay on this device.', error);
    }

    if (imported.length > 0) {
        const count = imported.length === 1 ? '1 project' : `${imported.length} projects`;
        useToast().success(`Moved ${count} from this device to your account`);
    }
    return imported;
}

// A session that expires during a long call would otherwise drop every
// focus session without a word: say so once, and mark the app not synced.
function watchForExpiredSession() {
    axios.interceptors.response.use(undefined, (error) => {
        const status = error.response?.status;
        if ((status === 401 || status === 419) && !discordSession.expired) {
            discordSession.expired = true;
            useToast().error('Your Discord sign-in expired, so new sessions are only saved on this device. Reopen the Activity to sign in again.');
        }
        return Promise.reject(error);
    });
}

/**
 * Discord's window to invite friends to this call's Activity. Only in a
 * server's call, and it fails without the permission to invite.
 */
export async function inviteToActivity() {
    if (!authenticated || !isServerCall) throw new Error('Inviting needs a server call, signed in.');
    await sdk.commands.openInviteDialog();
}

/**
 * Open a link outside the app. In the Activity's frame a plain link goes
 * nowhere: Discord opens it, and asks first for sites it does not know.
 */
export async function openLink(url) {
    if (sdk) {
        await sdk.commands.openExternalLink({ url });
        return;
    }
    window.open(url, '_blank', 'noopener');
}

const flushPresence = () => {
    if (!authenticated || !pendingPresence) return;
    const activity = pendingPresence;
    pendingPresence = null;
    sdk.commands.setActivity({ activity }).catch((error) => {
        console.warn('Could not update Discord presence.', error);
    });
};

let timerActivity = null;

// Friends see the session is a group one, and with how many others.
const withParty = (activity) => {
    const others = discordSession.participants.filter((p) => p.id !== discordSession.user?.id).length;
    return {
        ...activity,
        ...(others > 0 && { state: others === 1 ? 'With 1 other' : `With ${others} others` }),
        party: { id: discordInstanceId },
    };
};

/**
 * Show the timer in the user's Discord status. Calls made before the SDK
 * is authenticated are kept, and the latest one is sent once it is.
 */
export function setPresence(activity) {
    if (!isDiscordActivity) return;
    timerActivity = activity;
    pendingPresence = withParty(activity);
    flushPresence();
}

watch(() => discordSession.participants.length, () => {
    if (timerActivity) setPresence(timerActivity);
});

const PRESENCE_DETAILS = {
    pomodoro: 'Focusing',
    short_break: 'On a short break',
    long_break: 'On a long break',
};

// Project names are deliberately left out: presence is visible to
// the user's friends.
export function timerPresence({ timerType, isRunning, isPaused, secondsLeft }) {
    if (isRunning) {
        return {
            type: 0,
            details: PRESENCE_DETAILS[timerType],
            timestamps: { end: Date.now() + secondsLeft * 1000 },
        };
    }
    return {
        type: 0,
        details: isPaused ? `Paused · ${PRESENCE_DETAILS[timerType]}` : 'Ready to focus',
    };
}
