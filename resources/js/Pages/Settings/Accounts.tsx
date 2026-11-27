import { Head, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { MailShell } from '@/Components/Mail/MailShell';
import { Icon, IconButton } from '@/Components/Mail/ui';
import { api as mailApi, ApiError } from '@/lib/api';
import { formatRelative } from '@/lib/dates';
import { isMockEnabled } from '@/lib/mock/flag';
import { errorMessage, useMail } from '@/store/mail';
import type { Account, Folder, ProviderPreset } from '@/types/mail';

type FieldErrors = Record<string, string[]>;

interface ApiResult<T> {
    ok: boolean;
    status: number;
    data: T | null;
    message: string | null;
    errors: FieldErrors;
}

const COLORS = ['#0b57d0', '#d93025', '#188038', '#e37400', '#9334e6', '#00796b', '#c2185b', '#5f6368'];

/** Run a call of the shared api client (HTTP or mock) and normalise its outcome for the forms below. */
async function run<T>(call: () => Promise<T>): Promise<ApiResult<T>> {
    try {
        const data = await call();
        return { ok: true, status: 200, data, message: null, errors: {} };
    } catch (error) {
        if (error instanceof ApiError) {
            return { ok: false, status: error.status, data: null, message: error.message, errors: error.errors };
        }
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
    'w-full rounded border border-[#747775] px-3 py-2.5 text-sm outline-none focus:border-accent focus:ring-1 focus:ring-accent';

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
            className="rounded-full bg-accent px-6 py-2.5 text-sm font-medium text-white hover:bg-[#0a4cb8] disabled:opacity-60"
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
        const result = await run(() => mailApi.testAccount(payload));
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
        const result = await run(() => mailApi.createAccount(payload));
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
                            className="rounded-full bg-accent px-6 py-2.5 text-sm font-medium text-white hover:bg-[#0a4cb8] disabled:opacity-60"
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

        const result = await run(() => mailApi.updateAccount(account.id, body));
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
                        className="rounded-full bg-accent px-6 py-2.5 text-sm font-medium text-white hover:bg-[#0a4cb8] disabled:opacity-60"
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
        const result = await run(() => mailApi.deleteAccount(account.id));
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
                ¿Eliminar <strong>{account.email}</strong> de PiT? Se borrará la copia local de sus correos; los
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
// Page: Ajustes (General / Cuentas / Etiquetas), laid out like Gmail's settings
// ---------------------------------------------------------------------------

type Dialog =
    | { kind: 'add' }
    | { kind: 'edit'; account: Account }
    | { kind: 'delete'; account: Account }
    | null;

type Tab = 'general' | 'accounts' | 'labels';

const TABS: { key: Tab; label: string }[] = [
    { key: 'general', label: 'General' },
    { key: 'accounts', label: 'Cuentas' },
    { key: 'labels', label: 'Etiquetas' },
];

function SettingsRow({ title, children, action }: { title: string; children?: ReactNode; action?: ReactNode }) {
    return (
        <div className="flex flex-wrap items-center gap-x-6 gap-y-2 border-b border-line px-4 py-4 sm:px-8">
            <div className="w-full shrink-0 text-sm font-medium sm:w-56">{title}</div>
            <div className="min-w-0 flex-1 text-sm text-[#444746]">{children}</div>
            {action}
        </div>
    );
}

function AccountsTab({
    accounts,
    setAccounts,
    presets,
    presetsError,
}: {
    accounts: Account[];
    setAccounts: (update: (current: Account[]) => Account[]) => void;
    presets: ProviderPreset[];
    presetsError: string | null;
}) {
    const [dialog, setDialog] = useState<Dialog>(null);
    const close = useCallback(() => setDialog(null), []);
    const changed = () => void useMail.getState().refreshFolders();
    const canAdd = (usePage().props.auth as { user?: { can_add_accounts?: boolean } | null } | undefined)?.user?.can_add_accounts ?? false;

    return (
        <>
            <div className="flex items-center justify-between px-4 py-4 sm:px-8">
                <p className="text-sm text-[#444746]">
                    {canAdd ? 'Cuentas de correo que lees y desde las que envías.' : 'Tu buzón de Nebulio. Para añadir otras cuentas, habla con el administrador.'}
                </p>
                {canAdd && (
                    <PrimaryButton onClick={() => setDialog({ kind: 'add' })} disabled={presets.length === 0}>
                        Añadir cuenta
                    </PrimaryButton>
                )}
            </div>
            {presetsError && <p role="alert" className="px-8 pb-2 text-sm text-red-700">{presetsError}</p>}

            <table className="w-full text-left text-sm">
                <thead>
                    <tr className="border-y border-line text-xs text-[#5f6368]">
                        <th scope="col" className="px-4 py-2 font-medium sm:pl-8">Cuenta</th>
                        <th scope="col" className="hidden px-4 py-2 font-medium md:table-cell">Estado</th>
                        <th scope="col" className="hidden px-4 py-2 font-medium lg:table-cell">Envío</th>
                        <th scope="col" className="px-4 py-2 text-right font-medium sm:pr-8"><span className="sr-only">Acciones</span></th>
                    </tr>
                </thead>
                <tbody>
                    {accounts.length === 0 && (
                        <tr><td colSpan={4} className="px-8 py-10 text-center text-[#5f6368]">Aún no has añadido ninguna cuenta.</td></tr>
                    )}
                    {accounts.map((account) => (
                        <tr key={account.id} className="border-b border-line hover:bg-row-hover">
                            <td className="px-4 py-3 sm:pl-8">
                                <div className="flex items-center gap-3">
                                    <Avatar account={account} />
                                    <div className="min-w-0">
                                        <div className="truncate font-medium">{account.name}</div>
                                        <div className="truncate text-xs text-[#5f6368]">{account.email}</div>
                                    </div>
                                </div>
                            </td>
                            <td className="hidden px-4 py-3 md:table-cell">
                                {account.last_error ? (
                                    <span className="flex items-center gap-1 text-[#b3261e]"><Icon name="error" size={16} /> {account.last_error}</span>
                                ) : (
                                    <span className="flex items-center gap-1 text-[#188038]">
                                        <Icon name="check_circle" size={16} />
                                        {account.last_synced_at ? `Sincronizada ${formatRelative(new Date(account.last_synced_at)) || new Date(account.last_synced_at).toLocaleDateString('es-ES')}` : 'Conectada · pendiente de sincronizar'}
                                    </span>
                                )}
                            </td>
                            <td className="hidden px-4 py-3 text-[#444746] lg:table-cell">{account.outgoing_driver === 'mailjet' ? 'Mailjet' : 'SMTP'}</td>
                            <td className="px-4 py-3 text-right whitespace-nowrap sm:pr-8">
                                <TextButton onClick={() => setDialog({ kind: 'edit', account })}>Editar</TextButton>
                                <TextButton onClick={() => setDialog({ kind: 'delete', account })}>Eliminar</TextButton>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>

            {dialog?.kind === 'add' && (
                <AddAccountWizard
                    presets={presets}
                    onClose={close}
                    onCreated={(account) => {
                        setAccounts((current) => [...current, account].sort((a, b) => a.name.localeCompare(b.name)));
                        changed();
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
                        changed();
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
                        changed();
                        close();
                    }}
                />
            )}
        </>
    );
}

function LabelsTab() {
    const folders = useMail((s) => s.folders);
    const accounts = useMail((s) => s.accounts);
    const [editing, setEditing] = useState<Folder | null>(null);
    const [name, setName] = useState('');
    const [error, setError] = useState<string | null>(null);
    const labels = folders.filter((f) => f.role === null);

    const rename = async () => {
        if (!editing || !name.trim()) return;
        const result = await run(() => mailApi.renameLabel(editing.id, name.trim()));
        if (!result.ok) return setError(result.message);
        setEditing(null);
        setError(null);
        await useMail.getState().refreshFolders();
    };

    const remove = async (folder: Folder) => {
        if (!window.confirm(`¿Eliminar la etiqueta "${folder.name}"? Los mensajes no se borran.`)) return;
        const result = await run(() => mailApi.deleteLabel(folder.id));
        if (!result.ok) return setError(result.message);
        await useMail.getState().refreshFolders();
    };

    return (
        <div>
            <p className="px-4 py-4 text-sm text-[#444746] sm:px-8">Las etiquetas organizan tus conversaciones. Se crean desde el botón + de la barra lateral.</p>
            {error && <p role="alert" className="px-8 pb-2 text-sm text-red-700">{error}</p>}
            <table className="w-full text-left text-sm">
                <thead>
                    <tr className="border-y border-line text-xs text-[#5f6368]">
                        <th scope="col" className="px-4 py-2 font-medium sm:pl-8">Etiqueta</th>
                        <th scope="col" className="hidden px-4 py-2 font-medium sm:table-cell">Cuenta</th>
                        <th scope="col" className="hidden px-4 py-2 font-medium sm:table-cell">Conversaciones</th>
                        <th scope="col" className="px-4 py-2 sm:pr-8"><span className="sr-only">Acciones</span></th>
                    </tr>
                </thead>
                <tbody>
                    {labels.length === 0 && <tr><td colSpan={4} className="px-8 py-10 text-center text-[#5f6368]">No hay etiquetas.</td></tr>}
                    {labels.map((f) => (
                        <tr key={f.id} className="border-b border-line hover:bg-row-hover">
                            <td className="px-4 py-2.5 sm:pl-8">
                                {editing?.id === f.id ? (
                                    <form onSubmit={(e) => { e.preventDefault(); void rename(); }} className="flex items-center gap-2">
                                        <input autoFocus aria-label="Nuevo nombre" value={name} onChange={(e) => setName(e.target.value)} className={`${inputClass} max-w-64 py-1.5`} />
                                        <PrimaryButton type="submit">Guardar</PrimaryButton>
                                        <TextButton onClick={() => setEditing(null)}>Cancelar</TextButton>
                                    </form>
                                ) : (
                                    f.name
                                )}
                            </td>
                            <td className="hidden px-4 py-2.5 text-[#444746] sm:table-cell">{accounts.find((a) => a.id === f.account_id)?.name}</td>
                            <td className="hidden px-4 py-2.5 text-[#444746] sm:table-cell">{f.total_count}</td>
                            <td className="px-4 py-2.5 text-right whitespace-nowrap sm:pr-8">
                                <TextButton onClick={() => { setEditing(f); setName(f.name); }}>Editar</TextButton>
                                <TextButton onClick={() => void remove(f)}>Eliminar</TextButton>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function GeneralTab() {
    const accounts = useMail((s) => s.accounts);
    return (
        <div>
            <SettingsRow title="Idioma">Español</SettingsRow>
            <SettingsRow title="Cuentas conectadas">{accounts.length === 0 ? 'Ninguna' : accounts.map((a) => a.email).join(', ')}</SettingsRow>
            <SettingsRow title="Atajos de teclado">Activados. Pulsa <kbd className="rounded border border-gray-300 bg-gray-50 px-1.5 font-mono text-xs">?</kbd> en la bandeja para ver la lista.</SettingsRow>
            <SettingsRow title="Imágenes externas">Se bloquean por defecto; puedes mostrarlas mensaje a mensaje.</SettingsRow>
            <SettingsRow title="Deshacer el envío">Los mensajes se retienen 5 segundos antes de enviarse.</SettingsRow>
        </div>
    );
}

export default function Accounts({ accounts: initial }: { accounts: Account[] }) {
    const [accounts, setAccounts] = useState<Account[]>(initial);
    const [presets, setPresets] = useState<ProviderPreset[]>([]);
    const [presetsError, setPresetsError] = useState<string | null>(null);
    const [tab, setTab] = useState<Tab>('accounts');

    // Demo mode: the server knows nothing about the mock accounts.
    useEffect(() => {
        if (isMockEnabled()) void mailApi.accounts().then(setAccounts);
    }, []);

    useEffect(() => {
        run(() => mailApi.providers()).then((result) => {
            if (result.ok && result.data) {
                setPresets(result.data);
            } else {
                setPresetsError(result.message ?? errorMessage(null));
            }
        });
    }, []);

    return (
        <>
            <Head title="Ajustes" />
            <MailShell>
                <div className="thin-scroll flex h-full flex-col overflow-y-auto">
                    <div className="flex items-center gap-2 px-2 pt-3 sm:px-4">
                        <IconButton icon="arrow_back" label="Volver a Recibidos" onClick={() => (window.location.href = '/mail')} />
                        <h1 className="text-[22px] font-normal">Ajustes</h1>
                    </div>
                    <div role="tablist" aria-label="Secciones de ajustes" className="mt-2 flex shrink-0 border-b border-line px-2 sm:px-6">
                        {TABS.map((t) => (
                            <button
                                key={t.key}
                                type="button"
                                role="tab"
                                aria-selected={tab === t.key}
                                onClick={() => setTab(t.key)}
                                className={`relative h-12 px-4 text-sm font-medium ${tab === t.key ? 'text-accent' : 'text-[#444746] hover:bg-black/5'}`}
                            >
                                {t.label}
                                {tab === t.key && <span className="absolute inset-x-0 bottom-0 h-[3px] rounded-t bg-accent" />}
                            </button>
                        ))}
                    </div>
                    <div role="tabpanel">
                        {tab === 'general' && <GeneralTab />}
                        {tab === 'accounts' && <AccountsTab accounts={accounts} setAccounts={setAccounts} presets={presets} presetsError={presetsError} />}
                        {tab === 'labels' && <LabelsTab />}
                    </div>
                </div>
            </MailShell>
        </>
    );
}
