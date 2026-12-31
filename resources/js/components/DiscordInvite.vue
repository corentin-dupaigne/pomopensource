<template>
    <!-- The icon alone, shaded to stay seen on light backgrounds. -->
    <button
        v-if="url && round"
        type="button"
        @click="join"
        :aria-label="isNew ? 'Join the new pomopensource server on Discord' : 'Join the pomopensource server on Discord'"
        title="Join the pomopensource server"
        class="flex items-center justify-center p-2 text-xl text-white/90 hover:text-white transition"
    >
        <!-- Positioned by its parent (fixed in the corner), so the badge
             holds on to the icon instead. -->
        <span class="relative">
            <i class="fab fa-discord drop-shadow-[0_1px_2px_rgba(0,0,0,0.6)]" aria-hidden="true"></i>
            <!-- The server is new: few members yet, said before Discord shows it. -->
            <span
                v-if="isNew"
                class="new-badge absolute -top-4 -right-5 px-1.5 rounded-full bg-amber-400 text-neutral-900 text-[10px] font-bold uppercase leading-4 shadow"
                aria-hidden="true"
            >new</span>
        </span>
    </button>
    <button
        v-else-if="url"
        type="button"
        @click="join"
        class="inline-flex items-center gap-1.5 text-sm text-white/80 hover:text-white underline-offset-2 hover:underline transition"
    >
        <i class="fab fa-discord" aria-hidden="true"></i>
        <span><slot /></span>
    </button>
</template>

<script>
import { openLink } from '../discord.js';
import { countClick } from '../composables/clicks.js';
import { useToast } from '../composables/toast.js';

// The pomopensource community server, where people focus together.
export default {
    props: {
        url: { type: String, default: null },
        round: { type: Boolean, default: false },
        isNew: { type: Boolean, default: false },
    },
    setup(props) {
        const join = async () => {
            countClick('discord_invite');
            try {
                await openLink(props.url);
            } catch (error) {
                console.warn('Could not open the invite.', error);
                useToast().error(`Discord did not open the link. Join at ${props.url}`);
            }
        };

        return { join };
    },
};
</script>

<style scoped>
/* Draws the eye once, then stays still. */
.new-badge {
    animation: new-pop 0.6s ease-out 1s 2;
}

@keyframes new-pop {
    50% { transform: scale(1.25); }
}

@media (prefers-reduced-motion: reduce) {
    .new-badge { animation: none; }
}
</style>
