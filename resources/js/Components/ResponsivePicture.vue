<script setup>
/**
 * A responsive photo (App\Support\ResponsiveImages): AVIF and WebP sources with
 * their srcset, the WebP fallback, and width/height so the layout does not shift
 * while it loads. Lazy by default; only the hero photo (HeroStage) loads eagerly.
 * The alternative text comes from lang/ or from the Photo model, never written
 * in the component that uses it; pass "" when the photo is decorative.
 *
 * @typedef {Object} ResponsiveImage
 * @property {string} src
 * @property {number} width
 * @property {number} height
 * @property {{ avif: string, webp: string }} srcset
 * @property {boolean} [thumbnailOnly] Never shown wider than 360 px.
 */
defineOptions({ inheritAttrs: false });

defineProps({
    /** @type {import('vue').PropType<ResponsiveImage>} */
    image: {
        type: Object,
        required: true,
    },
    alt: {
        type: String,
        required: true,
    },
    /** How wide the photo is drawn, for the browser to pick a width. */
    sizes: {
        type: String,
        required: true,
    },
    loading: {
        type: String,
        default: 'lazy',
    },
    /** Class and style of the <picture>; any other attribute goes to the <img>. */
    pictureClass: {
        type: [String, Array, Object],
        default: null,
    },
    pictureStyle: {
        type: [String, Object],
        default: null,
    },
});
</script>

<template>
    <picture :class="pictureClass" :style="pictureStyle">
        <source type="image/avif" :srcset="image.srcset.avif" :sizes="sizes" />
        <source type="image/webp" :srcset="image.srcset.webp" :sizes="sizes" />
        <img v-bind="$attrs" :src="image.src" :alt="alt" :width="image.width" :height="image.height" :loading="loading" decoding="async" />
    </picture>
</template>
