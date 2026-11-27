import { Head } from '@inertiajs/react';
import { useCallback, useEffect, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import type { Account, ProviderPreset } from '../../types/mail';

type FieldErrors = Record<string, string[]>;

interface ApiResult<T> {
    ok: boolean;
    status: number;
    data: T | null;
    message: string | null;
    errors: FieldErrors;
}

const COLORS = ['#0b57d0', '#d93025', '#188038', '#e37400', '#9334e6', '#00796b', '#c2185b', '#5f6368'];

function csrfToken(): string {
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

async function api<T = unknown>(method: string, url: string, body?: unknown): Promise<ApiResult<T>> {
    try {
        const response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
        const json = response.status === 204 ? null : await response.json().catch(() => null);

        return {
            ok: response.ok,
            status: response.status,
            data: response.ok ? (json as T) : null,
            message: response.ok ? null : (json?.message ?? 'Error inesperado del servidor.'),
            errors: response.ok ? {} : (json?.errors ?? {}),
        };
    } catch {
        return { ok: false, status: 0, data: null, message: 'No se pudo contactar con el servidor.', errors: {} };
    }
}

/** First message of every error under `prefix` (e.g. "incoming" or "incoming.host"). */
function errorsFor(errors: FieldErrors, prefix: string): string[] {
    return Object.entries(errors)
        .filter(([key]) => key === prefix || key.startsWith(`${prefix}.`))
        .map(([, messages]) => messages[0]);
}

function Avatar({ account }: { account: Pick<Account, 'name' | 'color'> }) {
    return (
        <span
            className="flex size-10 shrink-0 items-center justify-center rounded-full text-base font-medium text-white"
            style={{ backgroundColor: account.color ?? '#5f6368' }}
            aria-hidden="true"
        >
            {account.name.trim().charAt(0).toUpperCase() || '?'}
        </span>
    );
}

function Modal({ title, onClose, children }: { title: string; onClose: () => void; children: ReactNode }) {
    useEffect(() => {
        const onKey = (event: KeyboardEvent) => event.key === 'Escape' && onClose();
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" role="presentation">
            <div
                role="dialog"
                aria-modal="true"
                aria-label={title}
                className="max-h-full w-full max-w-xl overflow-y-auto rounded-3xl bg-panel p-8 shadow-xl"
            >
                <h2 className="mb-6 text-xl font-normal">{title}</h2>
                {children}
            </div>
        </div>
    );
}

const inputClass =
    'w-full rounded-md border border-gray-300 px-3 py-2.5 text-sm outline-none focus:border-accent focus:ring-1 focus:ring-accent';

function Field({ label, error, children }: { label: string; error?: string; children: ReactNode }) {
    return (
        <label className="block">
            <span className="mb-1 block text-sm text-ink-muted">{label}</span>
            {children}
            {error && (
                <span role="alert" className="mt-1 block text-sm text-red-700">
                    {error}
                </span>
            )}
        </label>
    );
}

function PrimaryButton(props: React.ButtonHTMLAttributes<HTMLButtonElement>) {
    return (
        <button
            type="button"
            {...props}
            className="rounded-full bg-accent px-6 py-2.5 text-sm font-medium text-white hover:shadow disabled:opacity-60"
        />
    );
}

function TextButton(props: React.ButtonHTMLAttributes<HTMLButtonElement>) {
    return (
        <button
            type="button"
            {...props}
            className="rounded-full px-5 py-2.5 text-sm font-medium text-accent hover:bg-accent-soft disabled:opacity-60"
        />
    );
}

// ---------------------------------------------------------------------------
// Add account wizard
// ---------------------------------------------------------------------------

type ServerForm = {
    host: string;
    port: string;
    encryption: string;
    username: string;
    password: string;
};

interface WizardState {
    preset: ProviderPreset | null;
    name: string;
    email: string;
    color: string;
    incoming: ServerForm;
    sendWith: 'smtp' | 'mailjet';
    outgoing: ServerForm;
    sameCredentials: boolean;
    mailjetKey: string;
    mailjetSecret: string;
}

const emptyServer: ServerForm = { host: '', port: '', encryption: 'ssl', username: '', password: '' };

function serverFromPreset(values: ProviderPreset['incoming']): ServerForm {
    return {
        host: String(values.host ?? ''),
        port: String(values.port ?? ''),
        encryption: String(values.encryption ?? 'ssl'),
        username: '',
        password: '',
    };
}

function buildPayload(state: WizardState) {
    const preset = state.preset;
    const incoming = {
        host: state.incoming.host.trim(),
        port: Number(state.incoming.port),
        encryption: state.incoming.encryption,
        username: state.incoming.username.trim() || state.email.trim(),
        password: state.incoming.password,
        validate_cert: true,
    };

    const outgoing =
        state.sendWith === 'mailjet'
            ? { api_key: state.mailjetKey.trim(), api_secret: state.mailjetSecret.trim() }
            : {
                  host: state.outgoing.host.trim(),
                  port: Number(state.outgoing.port),
                  encryption: state.outgoing.encryption,
                  username: state.sameCredentials ? incoming.username : state.outgoing.username.trim(),
                  password: state.sameCredentials ? incoming.password : state.outgoing.password,
                  validate_cert: true,
              };

    return {
        name: state.name.trim() || state.email.trim(),
        email: state.email.trim(),
        color: state.color,
        incoming_driver: preset?.incoming_driver ?? 'imap',
        incoming,
        outgoing_driver: state.sendWith,
        outgoing,
    };
}

function ServerFields({
    value,
    onChange,
    errors,
    prefix,
    withCredentials,
}: {
    value: ServerForm;
    onChange: (next: ServerForm) => void;
    errors: FieldErrors;
    prefix: string;
    withCredentials: boolean;
}) {
    const set = (key: keyof ServerForm) => (event: { target: { value: string } }) =>
        onChange({ ...value, [key]: event.target.value });

    return (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Servidor" error={errors[`${prefix}.host`]?.[0]}>
                <input className={inputClass} value={value.host} onChange={set('host')} placeholder="mail.ejemplo.com" />
            </Field>
            <Field label="Puerto" error={errors[`${prefix}.port`]?.[0]}>
                <input className={inputClass} inputMode="numeric" value={value.port} onChange={set('port')} />
            </Field>
            <Field label="Seguridad" error={errors[`${prefix}.encryption`]?.[0]}>
                <select className={inputClass} value={value.encryption} onChange={set('encryption')}>
                    <option value="ssl">SSL/TLS</option>
                    <option value="starttls">STARTTLS</option>
                </select>
            </Field>
            {withCredentials && (
                <Field label="Usuario (vacío = tu email)" error={errors[`${prefix}.username`]?.[0]}>
                    <input
                        className={inputClass}
                        value={value.username}
                        onChange={set('username')}
                        autoComplete="off"
                    />
                </Field>
            )}
            {withCredentials && (
                <Field label="Contraseña" error={errors[`${prefix}.password`]?.[0]}>
                    <input
                        className={inputClass}
                        type="password"
                        value={value.password}
                        onChange={set('password')}
                        autoComplete="new-password"
                    />
                </Field>
            )}
        </div>
    );
}

function AddAccountWizard({
    presets,
    onClose,
    onCreated,
}: {
    presets: ProviderPreset[];
    onClose: () => void;
    onCreated: (account: Account) => void;
}) {
    const mailjet = presets.find((preset) => preset.outgoing_driver === 'mailjet') ?? null;
    const providers = presets.filter((preset) => preset.outgoing_driver !== 'mailjet');

    const [step, setStep] = useState(0);
    const [state, setState] = useState<WizardState>({
        preset: null,
        name: '',
        email: '',
        color: COLORS[0],
        incoming: emptyServer,
        sendWith: 'smtp',
        outgoing: emptyServer,
        sameCredentials: true,
        mailjetKey: '',
        mailjetSecret: '',
    });
    const [showAdvanced, setShowAdvanced] = useState(false);
    const [errors, setErrors] = useState<FieldErrors>({});
    const [message, setMessage] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [testedPayload, setTestedPayload] = useState<string | null>(null);

    const patch = (changes: Partial<WizardState>) => setState((current) => ({ ...current, ...changes }));

    const choose = (preset: ProviderPreset) => {
        patch({
            preset,
            incoming: serverFromPreset(preset.incoming),
            outgoing: serverFromPreset(preset.outgoing),
            sendWith: 'smtp',
        });
        setShowAdvanced(preset.key === 'imap');
        setStep(1);
    };

    const payload = buildPayload(state);
    const payloadKey = JSON.stringify(payload);
    const tested = testedPayload === payloadKey;

    const credentialsReady =
        state.email.includes('@') && state.incoming.password !== '' && state.incoming.host.trim() !== '';
    const outgoingReady =
        state.sendWith === 'mailjet'
            ? state.mailjetKey.trim() !== '' && state.mailjetSecret.trim() !== ''
            : state.outgoing.host.trim() !== '';

    const runTest = async () => {
        setBusy(true);
        setMessage(null);
        setErrors({});
        const result = await api('POST', '/mail/api/accounts/test', payload);
        setBusy(false);

        if (result.ok) {
            setTestedPayload(payloadKey);
            return;
        }
        setTestedPayload(null);
        setErrors(result.errors);
        setMessage(Object.keys(result.errors).length === 0 ? result.message : null);
    };

    const save = async (event: FormEvent) => {
        event.preventDefault();
        setBusy(true);
        setMessage(null);
        const result = await api<Account>('POST', '/mail/api/accounts', payload);
        setBusy(false);

        if (result.ok && result.data) {
            onCreated(result.data);
            return;
        }
        setTestedPayload(null);
        setErrors(result.errors);
        setMessage(Object.keys(result.errors).length === 0 ? result.message : null);
    };

    const incomingErrors = errorsFor(errors, 'incoming');
    const outgoingErrors = errorsFor(errors, 'outgoing');
    const otherErrors = ['name', 'email', 'color'].flatMap((key) => errorsFor(errors, key));

    return (
        <Modal title="Añadir cuenta" onClose={onClose}>
            <form onSubmit={save} className="space-y-6">
                <ol className="flex gap-2 text-xs text-ink-muted" aria-label="Pasos">
                    {['Proveedor', 'Cuenta', 'Envío', 'Probar'].map((label, index) => (
                        <li
                            key={label}
                            aria-current={index === step ? 'step' : undefined}
                            className={`rounded-full px-3 py-1 ${index === step ? 'bg-accent-soft text-accent' : ''}`}
                        >
                            {index + 1}. {label}
                        </li>
                    ))}
                </ol>

                {step === 0 && (
                    <div className="grid gap-3">
                        {providers.map((preset) => (
                            <button
                                type="button"
                                key={preset.key}
                                onClick={() => choose(preset)}
                                className="rounded-2xl border border-gray-200 px-5 py-4 text-left hover:bg-row-hover"
                            >
                                <span className="block font-medium">{preset.label}</span>
                                {preset.help && <span className="mt-1 block text-sm text-ink-muted">{preset.help}</span>}
                            </button>
                        ))}
                    </div>
                )}

                {step === 1 && state.preset && (
                    <div className="space-y-4">
                        {state.preset.help && (
                            <p className="rounded-2xl bg-accent-soft px-4 py-3 text-sm">{state.preset.help}</p>
                        )}
                        <Field label="Correo electrónico" error={errors.email?.[0]}>
                            <input
                                className={inputClass}
                                type="email"
                                autoComplete="off"
                                value={state.email}
                                onChange={(e) => patch({ email: e.target.value })}
                            />
                        </Field>
                        <Field label="Contraseña" error={errors['incoming.password']?.[0]}>
                            <input
                                className={inputClass}
                                type="password"
                                autoComplete="new-password"
                                value={state.incoming.password}
                                onChange={(e) => patch({ incoming: { ...state.incoming, password: e.target.value } })}
                            />
                        </Field>
                        <Field label="Nombre de la cuenta (opcional)" error={errors.name?.[0]}>
                            <input
                                className={inputClass}
                                value={state.name}
                                onChange={(e) => patch({ name: e.target.value })}
                            />
                        </Field>
                        <div>
                            <span className="mb-1 block text-sm text-ink-muted">Color</span>
                            <div className="flex gap-2">
                                {COLORS.map((color) => (
                                    <button
                                        type="button"
                                        key={color}
                                        aria-label={`Color ${color}`}
                                        aria-pressed={state.color === color}
                                        onClick={() => patch({ color })}
                                        className={`size-7 rounded-full ${state.color === color ? 'ring-2 ring-offset-2 ring-ink' : ''}`}
                                        style={{ backgroundColor: color }}
                                    />
                                ))}
                            </div>
                        </div>

                        <button
                            type="button"
                            onClick={() => setShowAdvanced(!showAdvanced)}
                            className="text-sm font-medium text-accent"
                            aria-expanded={showAdvanced}
                        >
                            Configuración avanzada
                        </button>
                        {showAdvanced && (
                            <ServerFields
                                value={state.incoming}
                                onChange={(incoming) => patch({ incoming })}
                                errors={errors}
                                prefix="incoming"
                                withCredentials
                            />
                        )}
                        {!showAdvanced && errorsFor(errors, 'incoming').length > 0 && (
                            <p role="alert" className="text-sm text-red-700">{incomingErrors[0]}</p>
                        )}
                    </div>
                )}

                {step === 2 && (
                    <div className="space-y-4">
                        <fieldset className="space-y-2">
                            <legend className="mb-1 text-sm text-ink-muted">¿Cómo se envía el correo?</legend>
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="radio"
                                    name="send-with"
                                    checked={state.sendWith === 'smtp'}
                                    onChange={() => patch({ sendWith: 'smtp' })}
                                />
                                Con el SMTP de la misma cuenta
                            </label>
                            {mailjet && (
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="radio"
                                        name="send-with"
                                        checked={state.sendWith === 'mailjet'}
                                        onChange={() => patch({ sendWith: 'mailjet' })}
                                    />
                                    Con Mailjet
                                </label>
                            )}
                        </fieldset>

                        {state.sendWith === 'smtp' && (
                            <>
                                <ServerFields
                                    value={state.outgoing}
                                    onChange={(outgoing) => patch({ outgoing })}
                                    errors={errors}
                                    prefix="outgoing"
                                    withCredentials={!state.sameCredentials}
                                />
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        checked={state.sameCredentials}
                                        onChange={(e) => patch({ sameCredentials: e.target.checked })}
                                    />
                                    Usar el mismo usuario y contraseña que para leer
                                </label>
                            </>
                        )}

                        {state.sendWith === 'mailjet' && (
                            <>
                                {mailjet?.help && (
                                    <p className="rounded-2xl bg-accent-soft px-4 py-3 text-sm">{mailjet.help}</p>
                                )}
                                <Field label="API key" error={errors['outgoing.api_key']?.[0]}>
                                    <input
                                        className={inputClass}
                                        value={state.mailjetKey}
                                        onChange={(e) => patch({ mailjetKey: e.target.value })}
                                        autoComplete="off"
                                    />
                                </Field>
                                <Field label="API secret" error={errors['outgoing.api_secret']?.[0]}>
                                    <input
                                        className={inputClass}
                                        type="password"
                                        value={state.mailjetSecret}
                                        onChange={(e) => patch({ mailjetSecret: e.target.value })}
                                        autoComplete="new-password"
                                    />
                                </Field>
                            </>
                        )}
                    </div>
                )}

                {step === 3 && (
                    <div className="space-y-4">
                        <p className="text-sm text-ink-muted">
                            Comprobaremos que podemos leer y enviar correo con estos datos antes de guardar la cuenta.
                        </p>
                        <ul className="space-y-2 text-sm" aria-live="polite">
                            <ConnectionLine label="Lectura (IMAP)" tested={tested} errors={incomingErrors} />
                            <ConnectionLine
                                label={state.sendWith === 'mailjet' ? 'Envío (Mailjet)' : 'Envío (SMTP)'}
                                tested={tested}
                                errors={outgoingErrors}
                            />
                        </ul>
                        {otherErrors.length > 0 && (
                            <p role="alert" className="text-sm text-red-700">{otherErrors[0]}</p>
                        )}
                        {message && <p role="alert" className="text-sm text-red-700">{message}</p>}
                        <TextButton onClick={runTest} disabled={busy}>
                            {busy ? 'Probando…' : 'Probar conexión'}
                        </TextButton>
                    </div>
                )}

                <div className="flex items-center justify-between pt-2">
                    <TextButton onClick={step === 0 ? onClose : () => setStep(step - 1)} disabled={busy}>
                        {step === 0 ? 'Cancelar' : 'Atrás'}
                    </TextButton>
                    {step === 1 && (
                        <PrimaryButton onClick={() => setStep(2)} disabled={!credentialsReady}>
                            Siguiente
                        </PrimaryButton>
                    )}
                    {step === 2 && (
                        <PrimaryButton onClick={() => setStep(3)} disabled={!outgoingReady}>
                            Siguiente
                        </PrimaryButton>
                    )}
                    {step === 3 && (
                        <button
                            type="submit"
                            disabled={busy || !tested}
                            className="rounded-full bg-accent px-6 py-2.5 text-sm font-medium text-white hover:shadow disabled:opacity-60"
                        >
                            Guardar cuenta
                        </button>
                    )}
                </div>
            </form>
        </Modal>
    );
}

function ConnectionLine({ label, tested, errors }: { label: string; tested: boolean; errors: string[] }) {
    if (errors.length > 0) {
        return (
            <li className="text-red-700">
                <span className="font-medium">{label}:</span> {errors[0]}
            </li>
        );
    }
    return (
        <li className={tested ? 'text-green-700' : 'text-ink-muted'}>
            <span className="font-medium">{label}:</span> {tested ? 'conexión correcta' : 'sin probar'}
        </li>
    );
}

// ---------------------------------------------------------------------------
// Edit / delete
// ---------------------------------------------------------------------------

function EditAccountDialog({
    account,
    onClose,
    onSaved,
}: {
    account: Account;
    onClose: () => void;
    onSaved: (account: Account) => void;
}) {
    const [name, setName] = useState(account.name);
    const [color, setColor] = useState(account.color ?? COLORS[0]);
    const [password, setPassword] = useState('');
    const [alsoSmtp, setAlsoSmtp] = useState(account.outgoing_driver === 'smtp');
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<FieldErrors>({});
    const [message, setMessage] = useState<string | null>(null);

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        setBusy(true);
        setMessage(null);
        setErrors({});

        const body: Record<string, unknown> = { name: name.trim(), color };
        if (password !== '') {
            body.incoming = { password };
            if (alsoSmtp && account.outgoing_driver === 'smtp') {
                body.outgoing = { password };
            }
        }

        const result = await api<Account>('PATCH', `/mail/api/accounts/${account.id}`, body);
        setBusy(false);

        if (result.ok && result.data) {
            onSaved(result.data);
            return;
        }
        setErrors(result.errors);
        setMessage(Object.keys(result.errors).length === 0 ? result.message : null);
    };

    return (
        <Modal title="Editar cuenta" onClose={onClose}>
            <form onSubmit={submit} className="space-y-4">
                <p className="text-sm text-ink-muted">{account.email}</p>
                <Field label="Nombre" error={errors.name?.[0]}>
                    <input className={inputClass} value={name} onChange={(e) => setName(e.target.value)} />
                </Field>
                <div>
                    <span className="mb-1 block text-sm text-ink-muted">Color</span>
                    <div className="flex gap-2">
                        {COLORS.map((option) => (
                            <button
                                type="button"
                                key={option}
                                aria-label={`Color ${option}`}
                                aria-pressed={color === option}
                                onClick={() => setColor(option)}
                                className={`size-7 rounded-full ${color === option ? 'ring-2 ring-offset-2 ring-ink' : ''}`}
                                style={{ backgroundColor: option }}
                            />
                        ))}
                    </div>
                </div>
                <Field label="Nueva contraseña (vacío = conservar la actual)" error={errors['incoming.password']?.[0]}>
                    <input
                        className={inputClass}
                        type="password"
                        autoComplete="new-password"
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                    />
                </Field>
                {password !== '' && account.outgoing_driver === 'smtp' && (
                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={alsoSmtp} onChange={(e) => setAlsoSmtp(e.target.checked)} />
                        Usarla también para enviar (SMTP)
                    </label>
                )}
                {password !== '' && (
                    <p className="text-sm text-ink-muted">Se volverá a probar la conexión antes de guardar.</p>
                )}
                {errorsFor(errors, 'incoming').length > 0 && (
                    <p role="alert" className="text-sm text-red-700">Lectura: {errorsFor(errors, 'incoming')[0]}</p>
                )}
                {errorsFor(errors, 'outgoing').length > 0 && (
                    <p role="alert" className="text-sm text-red-700">Envío: {errorsFor(errors, 'outgoing')[0]}</p>
                )}
                {message && <p role="alert" className="text-sm text-red-700">{message}</p>}
                <div className="flex items-center justify-between pt-2">
                    <TextButton onClick={onClose} disabled={busy}>Cancelar</TextButton>
                    <button
                        type="submit"
                        disabled={busy}
                        className="rounded-full bg-accent px-6 py-2.5 text-sm font-medium text-white hover:shadow disabled:opacity-60"
                    >
                        {busy ? 'Guardando…' : 'Guardar'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

function DeleteAccountDialog({
    account,
    onClose,
    onDeleted,
}: {
    account: Account;
    onClose: () => void;
    onDeleted: (id: number) => void;
}) {
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState<string | null>(null);

    const confirm = async () => {
        setBusy(true);
        const result = await api('DELETE', `/mail/api/accounts/${account.id}`);
        setBusy(false);

        if (result.ok) {
            onDeleted(account.id);
            return;
        }
        setMessage(result.message);
    };

    return (
        <Modal title="Eliminar cuenta" onClose={onClose}>
            <p className="text-sm">
                ¿Eliminar <strong>{account.email}</strong> de MailCore? Se borrará la copia local de sus correos; los
                mensajes del servidor no se tocan.
            </p>
            {message && <p role="alert" className="mt-3 text-sm text-red-700">{message}</p>}
            <div className="mt-6 flex items-center justify-between">
                <TextButton onClick={onClose} disabled={busy}>Cancelar</TextButton>
                <button
                    type="button"
                    onClick={confirm}
                    disabled={busy}
                    className="rounded-full bg-red-700 px-6 py-2.5 text-sm font-medium text-white hover:shadow disabled:opacity-60"
                >
                    {busy ? 'Eliminando…' : 'Eliminar'}
                </button>
            </div>
        </Modal>
    );
}

// ---------------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------------

type Dialog =
    | { kind: 'add' }
    | { kind: 'edit'; account: Account }
    | { kind: 'delete'; account: Account }
    | null;

export default function Accounts({ accounts: initial }: { accounts: Account[] }) {
    const [accounts, setAccounts] = useState<Account[]>(initial);
    const [presets, setPresets] = useState<ProviderPreset[]>([]);
    const [presetsError, setPresetsError] = useState<string | null>(null);
    const [dialog, setDialog] = useState<Dialog>(null);

    useEffect(() => {
        api<ProviderPreset[]>('GET', '/mail/api/providers').then((result) => {
            if (result.ok && result.data) {
                setPresets(result.data);
            } else {
                setPresetsError(result.message);
            }
        });
    }, []);

    const close = useCallback(() => setDialog(null), []);

    return (
        <>
            <Head title="Cuentas" />
            <div className="mx-auto max-w-3xl p-4 sm:p-8">
                <a href="/mail" className="text-sm text-accent hover:underline">
                    ← Volver al correo
                </a>
                <div className="mt-4 flex items-center justify-between">
                    <h1 className="text-2xl font-normal">Cuentas de correo</h1>
                    <PrimaryButton onClick={() => setDialog({ kind: 'add' })} disabled={presets.length === 0}>
                        Añadir cuenta
                    </PrimaryButton>
                </div>
                {presetsError && <p role="alert" className="mt-2 text-sm text-red-700">{presetsError}</p>}

                <ul className="mt-6 space-y-3">
                    {accounts.length === 0 && (
                        <li className="rounded-3xl bg-panel p-8 text-center text-sm text-ink-muted">
                            Aún no has añadido ninguna cuenta.
                        </li>
                    )}
                    {accounts.map((account) => (
                        <li key={account.id} className="flex items-center gap-4 rounded-3xl bg-panel p-5 shadow-sm">
                            <Avatar account={account} />
                            <div className="min-w-0 flex-1">
                                <p className="truncate font-medium">{account.name}</p>
                                <p className="truncate text-sm text-ink-muted">{account.email}</p>
                                {account.last_error ? (
                                    <p className="mt-1 text-sm text-red-700">Error: {account.last_error}</p>
                                ) : (
                                    <p className="mt-1 text-sm text-green-700">
                                        {account.last_synced_at
                                            ? `Sincronizada ${new Date(account.last_synced_at).toLocaleString('es-ES')}`
                                            : 'Conectada · pendiente de sincronizar'}
                                    </p>
                                )}
                            </div>
                            <TextButton onClick={() => setDialog({ kind: 'edit', account })}>Editar</TextButton>
                            <TextButton onClick={() => setDialog({ kind: 'delete', account })}>Eliminar</TextButton>
                        </li>
                    ))}
                </ul>
            </div>

            {dialog?.kind === 'add' && (
                <AddAccountWizard
                    presets={presets}
                    onClose={close}
                    onCreated={(account) => {
                        setAccounts((current) => [...current, account].sort((a, b) => a.name.localeCompare(b.name)));
                        close();
                    }}
                />
            )}
            {dialog?.kind === 'edit' && (
                <EditAccountDialog
                    account={dialog.account}
                    onClose={close}
                    onSaved={(saved) => {
                        setAccounts((current) => current.map((item) => (item.id === saved.id ? saved : item)));
                        close();
                    }}
                />
            )}
            {dialog?.kind === 'delete' && (
                <DeleteAccountDialog
                    account={dialog.account}
                    onClose={close}
                    onDeleted={(id) => {
                        setAccounts((current) => current.filter((item) => item.id !== id));
                        close();
                    }}
                />
            )}
        </>
    );
}
