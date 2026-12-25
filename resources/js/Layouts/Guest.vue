<script setup>
import SchoolDino from '@/Components/SchoolDino.vue'
import HugWordmark from '@/Components/HugWordmark.vue'

import { Link } from '@inertiajs/vue3';
</script>

<template>
    <div class="workspace-shell workspace-auth min-h-screen ">
        <div class="hug-welcome">

            <Link href="/" class="text-3xl font-extrabold tracking-tight">
                <HugWordmark />
            </Link>
            <SchoolDino />
        </div>

        <div class="hug-panel w-full sm:max-w-md mt-6 px-6 py-4 bg-white border border-gray-200 shadow-sm overflow-hidden sm:rounded-lg">
            <slot />
        </div>
    </div>
</template>
