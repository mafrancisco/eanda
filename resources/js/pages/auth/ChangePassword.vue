<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { logout } from '@/routes';
import { update } from '@/routes/password/change';

defineOptions({
    layout: {
        title: 'Set a new password',
        description:
            'Your account uses a temporary password. Choose a new one to continue.',
    },
});
</script>

<template>
    <Head title="Set a new password" />

    <Form
        v-bind="update.form()"
        :reset-on-success="[
            'current_password',
            'password',
            'password_confirmation',
        ]"
        v-slot="{ errors, processing }"
        class="flex flex-col gap-6"
    >
        <div class="grid gap-2">
            <Label for="current_password">Temporary password</Label>
            <PasswordInput
                id="current_password"
                name="current_password"
                required
                v-focus
                autocomplete="current-password"
            />
            <InputError :message="errors.current_password" />
        </div>
        <div class="grid gap-2">
            <Label for="password">New password</Label>
            <PasswordInput
                id="password"
                name="password"
                required
                autocomplete="new-password"
            />
            <InputError :message="errors.password" />
        </div>
        <div class="grid gap-2">
            <Label for="password_confirmation">Confirm new password</Label>
            <PasswordInput
                id="password_confirmation"
                name="password_confirmation"
                required
                autocomplete="new-password"
            />
        </div>
        <Button type="submit" class="w-full" :disabled="processing">
            <Spinner v-if="processing" />
            Save password
        </Button>
        <Link
            :href="logout()"
            as="button"
            class="text-center text-sm text-muted-foreground underline-offset-4 hover:underline"
            >Sign out</Link
        >
    </Form>
</template>
