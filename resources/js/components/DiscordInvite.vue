<template>
    <!-- The icon alone, shaded to stay seen on light backgrounds. -->
    <button
        v-if="url && round"
        type="button"
        @click="join"
        aria-label="Join the pomopensource server on Discord"
        title="Join the pomopensource server"
        class="flex items-center justify-center p-2 text-xl text-white/90 hover:text-white transition"
    >
        <i class="fab fa-discord drop-shadow-[0_1px_2px_rgba(0,0,0,0.6)]" aria-hidden="true"></i>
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
