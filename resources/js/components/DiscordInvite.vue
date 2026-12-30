<template>
    <button
        v-if="url"
        type="button"
        @click="join"
        class="inline-flex items-center gap-1.5 text-sm text-white/60 hover:text-white underline-offset-2 hover:underline transition"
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
