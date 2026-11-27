import { Head, useForm, usePage } from '@inertiajs/react';
import { useEffect, useId, useRef, useState, type FormEvent, type InputHTMLAttributes, type ReactNode } from 'react';

/**
 * Two-step sign-in modelled on the familiar Google account flow
 * (email first, then password), branded as PiT.
 */
export default function Login() {
    const form = useForm({ email: '', password: '', remember: true });
    const [step, setStep] = useState<'email' | 'password'>('email');
    // An error that arrived with the redirect (e.g. "access revoked") rather than from this form.
    const initialError = (usePage().props.errors as Record<string, string> | undefined)?.email ?? null;
    const [emailError, setEmailError] = useState<string | null>(initialError);
    const [showPassword, setShowPassword] = useState(false);

    const serverError = form.errors.email ?? form.errors.password ?? null;

    const next = (event: FormEvent) => {
        event.preventDefault();
        const email = form.data.email.trim();

        if (email === '') {
            setEmailError('Introduce un correo electrónico');
            return;
        }
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            setEmailError('Introduce un correo electrónico válido');
            return;
        }

        setEmailError(null);
        form.setData('email', email);
        form.clearErrors();
        setStep('password');
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (form.data.password === '') {
            form.setError('password', 'Introduce una contraseña');
            return;
        }
        form.post('/mail/login', { onFinish: () => form.reset('password') });
    };

    const back = () => {
        form.reset('password');
        form.clearErrors();
        setStep('email');
    };

    return (
        <>
            <Head title="Iniciar sesión" />
            <div className="flex min-h-full flex-col bg-panel sm:items-center sm:justify-center sm:bg-signin-bg sm:px-6 sm:py-10">
                <main className="w-full rounded-none bg-panel px-6 pb-8 pt-6 sm:max-w-[1040px] sm:rounded-[28px] sm:p-9">
                    <div className="grid gap-x-6 gap-y-8 md:grid-cols-2">
                        <section>
                            <img src="/brand/logo-mark.svg" alt="PiT" width={48} height={48} className="mb-6 size-12" />
                            {step === 'email' ? (
                                <>
                                    <h1 className="text-[36px] leading-[44px] font-normal text-ink">Iniciar sesión</h1>
                                    <p className="mt-4 text-base text-ink">Usa tu cuenta de PiT</p>
                                </>
                            ) : (
                                <>
                                    <h1 className="text-[36px] leading-[44px] font-normal text-ink">Te damos la bienvenida</h1>
                                    <button
                                        type="button"
                                        onClick={back}
                                        className="mt-4 inline-flex max-w-full items-center gap-2 rounded-full border border-[#747775] py-[3px] pl-[3px] pr-3 text-sm font-medium text-ink hover:bg-[#f2f2f2]"
                                    >
                                        <Avatar email={form.data.email} />
                                        <span className="truncate">{form.data.email}</span>
                                        <span className="material-symbols-outlined text-[20px]" aria-hidden>
                                            expand_more
                                        </span>
                                    </button>
                                </>
                            )}
                        </section>

                        <section className="md:pt-[108px]">
                            {step === 'email' ? (
                                <form onSubmit={next} noValidate>
                                    <OutlinedField
                                        label="Correo electrónico"
                                        type="email"
                                        autoComplete="username"
                                        autoFocus
                                        value={form.data.email}
                                        onChange={(e) => form.setData('email', e.target.value)}
                                        error={emailError}
                                    />
                                    <p className="mt-10 text-sm leading-5 text-ink-muted">
                                        Es un correo privado. Si no tienes cuenta, pídesela al administrador de PiT.
                                    </p>
                                    <Actions>
                                        <PrimaryButton>Siguiente</PrimaryButton>
                                    </Actions>
                                </form>
                            ) : (
                                <form onSubmit={submit} noValidate>
                                    <input type="email" autoComplete="username" value={form.data.email} readOnly hidden />
                                    <p className="mb-6 text-sm text-ink">Para continuar, verifica tu identidad</p>
                                    <OutlinedField
                                        label="Introduce tu contraseña"
                                        type={showPassword ? 'text' : 'password'}
                                        autoComplete="current-password"
                                        autoFocus
                                        value={form.data.password}
                                        onChange={(e) => form.setData('password', e.target.value)}
                                        error={serverError}
                                    />
                                    <div className="mt-3 flex flex-col gap-3">
                                        <Checkbox
                                            label="Mostrar contraseña"
                                            checked={showPassword}
                                            onChange={setShowPassword}
                                        />
                                        <Checkbox
                                            label="No cerrar sesión"
                                            checked={form.data.remember}
                                            onChange={(value) => form.setData('remember', value)}
                                        />
                                    </div>
                                    <Actions>
                                        <TextButton onClick={back}>Otra cuenta</TextButton>
                                        <PrimaryButton disabled={form.processing}>
                                            {form.processing ? 'Entrando…' : 'Siguiente'}
                                        </PrimaryButton>
                                    </Actions>
                                </form>
                            )}
                        </section>
                    </div>
                </main>

                <footer className="flex w-full items-center justify-between px-6 py-4 text-xs text-ink sm:max-w-[1040px] sm:px-0">
                    <span className="inline-flex items-center gap-1 rounded px-2 py-2 hover:bg-black/5">
                        Español (España)
                        <span className="material-symbols-outlined text-[18px]" aria-hidden>
                            arrow_drop_down
                        </span>
                    </span>
                    <nav className="flex gap-1">
                        <span className="rounded px-3 py-2">Ayuda</span>
                        <span className="rounded px-3 py-2">Privacidad</span>
                        <span className="rounded px-3 py-2">Términos</span>
                    </nav>
                </footer>
            </div>
        </>
    );
}

type OutlinedFieldProps = InputHTMLAttributes<HTMLInputElement> & {
    label: string;
    error?: string | null;
};

/** Material 3 outlined text field with a floating label. */
function OutlinedField({ label, error, value, ...input }: OutlinedFieldProps) {
    const id = useId();
    const errorId = `${id}-error`;
    const inputRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (error) inputRef.current?.focus();
    }, [error]);

    return (
        <div>
            <div className="group relative">
                <input
                    {...input}
                    ref={inputRef}
                    id={id}
                    value={value}
                    placeholder=" "
                    aria-invalid={error ? true : undefined}
                    aria-describedby={error ? errorId : undefined}
                    className={`peer block h-14 w-full rounded-[4px] border bg-transparent px-[15px] pt-1 text-base text-ink outline-none transition-[border-color] ${
                        error
                            ? 'border-danger focus:border-2 focus:border-danger focus:px-[14px]'
                            : 'border-field-border focus:border-2 focus:border-accent focus:px-[14px]'
                    }`}
                />
                <label
                    htmlFor={id}
                    className={`pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 bg-panel px-1 text-base transition-all
                        peer-focus:top-0 peer-focus:text-xs peer-[:not(:placeholder-shown)]:top-0 peer-[:not(:placeholder-shown)]:text-xs ${
                            error ? 'text-danger' : 'text-ink-muted peer-focus:text-accent'
                        }`}
                >
                    {label}
                </label>
            </div>
            {error && (
                <p id={errorId} role="alert" className="mt-2 flex items-center gap-2 text-xs text-danger">
                    <span className="material-symbols-outlined text-[16px]" aria-hidden style={{ fontVariationSettings: '"FILL" 1' }}>
                        error
                    </span>
                    {error}
                </p>
            )}
        </div>
    );
}

function Checkbox({ label, checked, onChange }: { label: string; checked: boolean; onChange: (value: boolean) => void }) {
    return (
        <label className="inline-flex w-fit cursor-pointer items-center gap-4 text-sm text-ink">
            <input
                type="checkbox"
                checked={checked}
                onChange={(e) => onChange(e.target.checked)}
                className="size-[18px] accent-accent"
            />
            {label}
        </label>
    );
}

function Actions({ children }: { children: ReactNode }) {
    return <div className="mt-10 flex items-center justify-end gap-2">{children}</div>;
}

function PrimaryButton({ children, disabled }: { children: ReactNode; disabled?: boolean }) {
    return (
        <button
            type="submit"
            disabled={disabled}
            className="h-10 rounded-full bg-accent px-6 text-sm font-medium text-white transition-shadow hover:shadow-[0_1px_2px_rgba(0,0,0,.3),0_1px_3px_1px_rgba(0,0,0,.15)] disabled:opacity-60"
        >
            {children}
        </button>
    );
}

function TextButton({ children, onClick }: { children: ReactNode; onClick: () => void }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className="h-10 rounded-full px-3 text-sm font-medium text-accent hover:bg-accent-soft/40"
        >
            {children}
        </button>
    );
}

/** Initial-letter avatar with a colour derived from the address. */
function Avatar({ email }: { email: string }) {
    const palette = ['#1a73e8', '#e8710a', '#188038', '#d93025', '#9334e6', '#12b5cb', '#c5221f', '#f29900'];
    let hash = 0;
    for (const char of email) hash = (hash * 31 + char.charCodeAt(0)) >>> 0;
    const color = palette[hash % palette.length];

    return (
        <span
            className="flex size-6 shrink-0 items-center justify-center rounded-full text-xs font-medium text-white"
            style={{ backgroundColor: color }}
            aria-hidden
        >
            {email.charAt(0).toUpperCase()}
        </span>
    );
}
