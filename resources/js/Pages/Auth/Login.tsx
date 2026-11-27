import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

export default function Login() {
    const form = useForm({ email: '', password: '', remember: false });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post('/mail/login', { onFinish: () => form.reset('password') });
    };

    return (
        <>
            <Head title="Iniciar sesión" />
            <div className="flex min-h-full items-center justify-center p-4">
                <form
                    onSubmit={submit}
                    className="w-full max-w-md space-y-6 rounded-3xl bg-panel p-10 shadow-sm"
                >
                    <div>
                        <h1 className="text-2xl font-normal">Iniciar sesión</h1>
                        <p className="mt-1 text-sm text-ink-muted">Accede a tu correo</p>
                    </div>

                    <label className="block">
                        <span className="sr-only">Email</span>
                        <input
                            type="email"
                            autoComplete="username"
                            placeholder="Correo electrónico"
                            value={form.data.email}
                            onChange={(e) => form.setData('email', e.target.value)}
                            className="w-full rounded-md border border-gray-300 px-4 py-3 outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                        />
                    </label>

                    <label className="block">
                        <span className="sr-only">Contraseña</span>
                        <input
                            type="password"
                            autoComplete="current-password"
                            placeholder="Contraseña"
                            value={form.data.password}
                            onChange={(e) => form.setData('password', e.target.value)}
                            className="w-full rounded-md border border-gray-300 px-4 py-3 outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                        />
                    </label>

                    {form.errors.email && (
                        <p role="alert" className="text-sm text-red-700">{form.errors.email}</p>
                    )}

                    <div className="flex items-center justify-between">
                        <label className="flex items-center gap-2 text-sm text-ink-muted">
                            <input
                                type="checkbox"
                                checked={form.data.remember}
                                onChange={(e) => form.setData('remember', e.target.checked)}
                            />
                            Recordarme
                        </label>
                        <button
                            type="submit"
                            disabled={form.processing}
                            className="rounded-full bg-accent px-6 py-2.5 text-sm font-medium text-white hover:shadow disabled:opacity-60"
                        >
                            Siguiente
                        </button>
                    </div>
                </form>
            </div>
        </>
    );
}
