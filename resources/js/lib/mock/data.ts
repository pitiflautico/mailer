import type { Account, AttachmentMeta, Folder, FolderRole, ID, MailAddress, ProviderPreset } from '@/types/mail';

/** A message as the mock server stores it (a superset of MessageDetail). */
export interface MockMessage {
    id: ID;
    account_id: ID;
    folder_id: ID;
    thread_key: string;
    subject: string;
    from: MailAddress;
    to: MailAddress[];
    cc: MailAddress[];
    date: string;
    is_seen: boolean;
    is_flagged: boolean;
    html: string;
    text: string;
    attachments: Omit<AttachmentMeta, 'url'>[];
    label_ids: ID[];
}

export interface MockState {
    accounts: Account[];
    folders: Folder[];
    messages: MockMessage[];
    nextId: number;
}

export const PROVIDERS: ProviderPreset[] = [
    {
        key: 'mailcore',
        label: 'MailCore (este servidor)',
        incoming_driver: 'imap',
        incoming: { host: 'mail.example.com', port: 993, encryption: 'ssl' },
        outgoing_driver: 'smtp',
        outgoing: { host: 'mail.example.com', port: 587, encryption: 'tls' },
        help: null,
    },
    {
        key: 'gmail',
        label: 'Gmail',
        incoming_driver: 'imap',
        incoming: { host: 'imap.gmail.com', port: 993, encryption: 'ssl' },
        outgoing_driver: 'smtp',
        outgoing: { host: 'smtp.gmail.com', port: 587, encryption: 'tls' },
        help: 'Gmail necesita una contraseña de aplicación.',
    },
];

const ME_PERSONAL: MailAddress = { email: 'dani@mailcore.local', name: 'Daniel Pérez' };
const ME_WORK: MailAddress = { email: 'daniel@estudiopinazo.example', name: 'Daniel Pérez' };

const MINUTE = 60_000;
const HOUR = 60 * MINUTE;
const DAY = 24 * HOUR;

const FONT = "font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;color:#202124";

function para(text: string): string {
    return `<p style="margin:0 0 12px">${text}</p>`;
}

function plainHtml(lines: string[]): string {
    return `<div style="${FONT}">${lines.map(para).join('')}</div>`;
}

function banner(color: string, label: string): string {
    const svg = `<svg xmlns='http://www.w3.org/2000/svg' width='600' height='140'><rect width='600' height='140' fill='${color}'/><text x='30' y='82' font-family='Arial' font-size='34' fill='white'>${label}</text></svg>`;
    // data-remote marks what a real server would strip while images are blocked.
    return `<img data-remote="1" alt="${label}" width="600" style="display:block;max-width:100%;height:auto" src="data:image/svg+xml;utf8,${encodeURIComponent(svg)}">`;
}

interface NewsletterItem {
    title: string;
    text: string;
    cta: string;
}

function newsletter(brand: string, color: string, headline: string, items: NewsletterItem[]): string {
    const rows = items
        .map(
            (item) => `
        <tr><td style="padding:18px 28px;border-bottom:1px solid #eceff1">
            <h2 style="margin:0 0 6px;font-size:18px;color:#202124">${item.title}</h2>
            <p style="margin:0 0 12px;color:#5f6368">${item.text}</p>
            <a href="https://example.com/${encodeURIComponent(item.cta)}" style="display:inline-block;background:${color};color:#fff;text-decoration:none;padding:9px 18px;border-radius:4px;font-size:13px">${item.cta}</a>
        </td></tr>`,
        )
        .join('');
    return `<div style="background:#f1f3f4;padding:16px 0;${FONT}">
    <table role="presentation" width="600" align="center" cellpadding="0" cellspacing="0" style="max-width:100%;background:#fff;border-radius:8px;overflow:hidden">
        <tr><td>${banner(color, brand)}</td></tr>
        <tr><td style="padding:24px 28px 6px"><h1 style="margin:0;font-size:24px">${headline}</h1></td></tr>
        ${rows}
        <tr><td style="padding:18px 28px;color:#80868b;font-size:12px">Recibes este correo porque te suscribiste a ${brand}. <a href="https://example.com/baja" style="color:#80868b">Darte de baja</a></td></tr>
    </table></div>`;
}

function stripHtml(html: string): string {
    return html
        .replace(/<style[\s\S]*?<\/style>/g, '')
        .replace(/<[^>]+>/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();
}

interface Seed {
    account: 1 | 2;
    folder: FolderRole;
    labels?: string[];
    from: MailAddress;
    subject: string;
    paragraphs?: string[];
    html?: string;
    ago: number; // ms
    seen?: boolean;
    flagged?: boolean;
    attachments?: Omit<AttachmentMeta, 'url' | 'index' | 'inline'>[];
    /** Further messages of the same conversation (offsets are relative to the first one). */
    replies?: { fromMe?: boolean; after: number; paragraphs: string[]; seen?: boolean; attachments?: Seed['attachments'] }[];
}

const person = (name: string, email: string): MailAddress => ({ name, email });

const SEEDS: Seed[] = [
    // ---------- Personal: inbox ----------
    { account: 1, folder: 'inbox', from: person('Lucía Martín', 'lucia.martin@gmail.example'), subject: 'Cena del viernes', paragraphs: ['Hola Dani,', '¿Te apetece cenar el viernes en el italiano nuevo de Malasaña? Había pensado en reservar para las 21:00. Avísame y lo hago hoy.', 'Un beso, Lucía'], ago: 12 * MINUTE, flagged: true, replies: [{ after: 4 * MINUTE, paragraphs: ['Se me olvidaba: Pablo también se apunta.'] }] },
    { account: 1, folder: 'inbox', from: person('Banco Cantabria', 'avisos@bancocantabria.example'), subject: 'Tu extracto de noviembre ya está disponible', paragraphs: ['Estimado cliente,', 'Ya puedes consultar tu extracto mensual en la banca online. Por seguridad, nunca te pediremos tus claves por correo.'], ago: 47 * MINUTE, attachments: [{ filename: 'extracto-2026-11.pdf', content_type: 'application/pdf', size: 184320 }], labels: ['Facturas'] },
    { account: 1, folder: 'inbox', from: person('Marta Ruiz', 'marta.ruiz@correo.example'), subject: 'Fotos del fin de semana', paragraphs: ['¡Ya las tengo! Te paso las mejores. La de la cumbre ha quedado increíble.', 'Si quieres alguna en alta resolución dímelo.'], ago: 2 * HOUR + 10 * MINUTE, seen: true, attachments: [{ filename: 'cumbre.jpg', content_type: 'image/jpeg', size: 2411724 }, { filename: 'refugio.jpg', content_type: 'image/jpeg', size: 1884411 }] },
    { account: 1, folder: 'inbox', from: person('Iberia Express', 'reservas@iberiaexpress.example'), subject: 'Confirmación de reserva · MAD → LIS · 12 dic', html: newsletter('Vuelos', '#d4351c', 'Tu viaje a Lisboa está confirmado', [{ title: 'Vuelo IB 3112', text: 'Madrid (MAD) 07:35 → Lisboa (LIS) 08:40. Código de reserva: QK7R2P.', cta: 'Gestionar reserva' }, { title: 'Facturación online', text: 'Abre 48 horas antes. Equipaje de mano incluido.', cta: 'Hacer check-in' }]), ago: 5 * HOUR, labels: ['Viajes'], attachments: [{ filename: 'tarjeta-embarque.pdf', content_type: 'application/pdf', size: 90112 }] },
    { account: 1, folder: 'inbox', from: person('Repartos Ágil', 'no-reply@repartosagil.example'), subject: 'Tu pedido #88231 llegará hoy', paragraphs: ['Tu paquete está en reparto y llegará entre las 14:00 y las 16:00.', 'Puedes seguirlo en tiempo real desde la app.'], ago: 7 * HOUR, seen: true },
    { account: 1, folder: 'inbox', from: person('Pablo Gil', 'pablo.gil@correo.example'), subject: 'Re: Piso en Lavapiés', paragraphs: ['Vale, entonces quedamos el sábado a las 11 para verlo. Llevo yo las llaves.'], ago: 1 * DAY + 3 * HOUR, seen: true, replies: [{ fromMe: true, after: 2 * HOUR, paragraphs: ['Perfecto, allí estaré.'], seen: true }, { after: 5 * HOUR, paragraphs: ['Por cierto, el propietario pide dos meses de fianza. ¿Te parece bien?'] }] },
    { account: 1, folder: 'inbox', from: person('Newsletter Dev Semanal', 'hola@devsemanal.example'), subject: 'Dev Semanal #212: PHP 8.5, Vite 8 y el fin de los frameworks', html: newsletter('Dev Semanal', '#6d28d9', 'Lo mejor de la semana', [{ title: 'PHP 8.5: lo que cambia', text: 'El operador pipe, mejoras en el motor y la deprecación de las últimas rarezas.', cta: 'Leer artículo' }, { title: 'Vite 8 y Rolldown', text: 'Builds hasta 10 veces más rápidos. Probamos migrar un monorepo real.', cta: 'Ver benchmark' }, { title: 'Testing sin mocks', text: 'Por qué cada vez más equipos prefieren servidores de prueba reales.', cta: 'Leer artículo' }]), ago: 1 * DAY + 8 * HOUR },
    { account: 1, folder: 'inbox', from: person('Seguros Ancla', 'clientes@segurosancla.example'), subject: 'Recibo de tu póliza del hogar', paragraphs: ['Adjuntamos el recibo correspondiente al próximo trimestre.', 'Se cargará en tu cuenta el día 5.'], ago: 2 * DAY, seen: true, labels: ['Facturas'], attachments: [{ filename: 'recibo-poliza.pdf', content_type: 'application/pdf', size: 65536 }] },
    { account: 1, folder: 'inbox', from: person('Sofía Navarro', 'sofia@correo.example'), subject: 'Cumpleaños de Álvaro', paragraphs: ['Que el sábado 6 es el cumple de Álvaro. Estamos organizando una sorpresa, ¿te sumas al regalo? Son 15 € por persona.'], ago: 2 * DAY + 4 * HOUR, flagged: true },
    { account: 1, folder: 'inbox', from: person('Cine Princesa', 'entradas@cineprincesa.example'), subject: 'Tus entradas para "La isla del faro"', paragraphs: ['Entradas compradas para el jueves a las 20:15, sala 3, butacas F7 y F8.'], ago: 3 * DAY, seen: true, attachments: [{ filename: 'entradas.pdf', content_type: 'application/pdf', size: 40960 }] },
    { account: 1, folder: 'inbox', from: person('Tienda de Café Origen', 'info@cafeorigen.example'), subject: '-20% en cafés de especialidad este fin de semana', html: newsletter('Café Origen', '#7c4a1e', 'Fin de semana del café', [{ title: 'Etiopía Yirgacheffe', text: 'Notas florales y cítricas. Tostado esta semana.', cta: 'Comprar' }, { title: 'Pack degustación', text: 'Cuatro orígenes, 250 g cada uno, envío gratis.', cta: 'Ver pack' }]), ago: 3 * DAY + 6 * HOUR, seen: true },
    { account: 1, folder: 'inbox', from: person('Ayuntamiento de Madrid', 'sede@madrid.example'), subject: 'Notificación: cita para renovación del DNI', paragraphs: ['Tu cita ha sido confirmada para el 4 de diciembre a las 10:20 en la oficina de Moratalaz.', 'Recuerda llevar una fotografía reciente.'], ago: 4 * DAY, seen: true },
    { account: 1, folder: 'inbox', from: person('GitHub', 'notifications@github.example'), subject: '[mailcore] Pull request #42: Webmail UI', paragraphs: ['pitiflautico requested your review on this pull request.', 'Cambios: 84 archivos, +6.120 −12.'], ago: 4 * DAY + 5 * HOUR },
    { account: 1, folder: 'inbox', from: person('Elena Torres', 'elena.torres@correo.example'), subject: 'Receta de la tarta de queso', paragraphs: ['Aquí tienes la receta que te prometí: 600 g de queso crema, 200 g de nata, 4 huevos, 150 g de azúcar y una cucharada de maicena. Horno a 180º unos 45 minutos.'], ago: 6 * DAY, seen: true },
    { account: 1, folder: 'inbox', from: person('Podcast Código Abierto', 'novedades@codigoabierto.example'), subject: 'Nuevo episodio: Autohospedar tu correo en 2026', html: newsletter('Código Abierto', '#0b7285', 'Nuevo episodio disponible', [{ title: 'Autohospedar tu correo en 2026', text: 'Hablamos de Postfix, Dovecot, DKIM, DMARC y por qué sigue valiendo la pena.', cta: 'Escuchar ahora' }]), ago: 7 * DAY, seen: true },
    { account: 1, folder: 'inbox', from: person('Carlos Vidal', 'carlos.vidal@correo.example'), subject: 'Presupuesto reforma cocina', paragraphs: ['Buenas Dani, te adjunto el presupuesto detallado. Incluye materiales y mano de obra; el plazo es de 3 semanas.', 'Cualquier duda me dices.'], ago: 9 * DAY, seen: true, attachments: [{ filename: 'presupuesto-cocina.pdf', content_type: 'application/pdf', size: 245760 }, { filename: 'planos.png', content_type: 'image/png', size: 512000 }], replies: [{ fromMe: true, after: 1 * DAY, paragraphs: ['Gracias Carlos. ¿Podéis empezar a mediados de enero?'], seen: true }, { after: 2 * DAY, paragraphs: ['Sin problema, os reservo la semana del 12.'], seen: true }] },
    { account: 1, folder: 'inbox', from: person('Biblioteca Municipal', 'prestamos@biblioteca.example'), subject: 'Recordatorio: devolución de libros', paragraphs: ['Tienes 2 préstamos que vencen el 3 de diciembre.'], ago: 11 * DAY, seen: true },
    { account: 1, folder: 'inbox', from: person('Notificaciones Streaming', 'info@streamplus.example'), subject: 'Tu suscripción se renovará pronto', paragraphs: ['El 1 de diciembre se renovará tu plan por 9,99 €.'], ago: 14 * DAY, seen: true },
    { account: 1, folder: 'inbox', from: person('Universidad Complutense', 'alumni@ucm.example'), subject: 'Encuesta de antiguos alumnos', paragraphs: ['Ayúdanos a mejorar respondiendo una breve encuesta de 5 minutos.'], ago: 400 * DAY, seen: true },
    { account: 1, folder: 'inbox', from: person('Hotel Alfama', 'reservas@hotelalfama.example'), subject: 'Tu estancia en Lisboa: información de llegada', paragraphs: ['Check-in desde las 15:00. Tu habitación es la 204, con vistas al río.'], ago: 22 * HOUR, labels: ['Viajes'] },
    // ---------- Personal: otros ----------
    { account: 1, folder: 'sent', from: ME_PERSONAL, subject: 'Re: Cena del viernes', paragraphs: ['Me apunto. ¡Reserva a las 21:00 mejor!'], ago: 3 * HOUR, seen: true },
    { account: 1, folder: 'sent', from: ME_PERSONAL, subject: 'Documentación del alquiler', paragraphs: ['Adjunto mi nómina y el contrato anterior.'], ago: 5 * DAY, seen: true, attachments: [{ filename: 'nomina-octubre.pdf', content_type: 'application/pdf', size: 120000 }] },
    { account: 1, folder: 'drafts', from: ME_PERSONAL, subject: 'Felicitación para Álvaro', paragraphs: ['¡Felicidades, Álvaro! Que cumplas muchos más'], ago: 6 * HOUR, seen: true },
    { account: 1, folder: 'junk', from: person('Premios Online', 'ganador@premios-gratis.example'), subject: '¡¡Has ganado un iPhone!! Reclama tu premio', paragraphs: ['Solo tienes que hacer clic en el enlace y facilitarnos tus datos bancarios.'], ago: 2 * DAY, seen: false },
    { account: 1, folder: 'trash', from: person('Ofertas Locas', 'promo@ofertaslocas.example'), subject: 'Última hora: hasta -70%', paragraphs: ['Liquidación total.'], ago: 8 * DAY, seen: true },
    { account: 1, folder: 'archive', from: person('Gestoría Pérez', 'info@gestoriaperez.example'), subject: 'Declaración de la renta 2025', paragraphs: ['Su declaración ha sido presentada correctamente. Adjuntamos el justificante.'], ago: 120 * DAY, seen: true, attachments: [{ filename: 'justificante-renta.pdf', content_type: 'application/pdf', size: 98304 }], labels: ['Facturas'] },
    { account: 1, folder: 'archive', from: person('Aerolíneas Sur', 'info@aerolineassur.example'), subject: 'Gracias por volar con nosotros', paragraphs: ['Esperamos que hayas disfrutado de tu viaje a Sevilla.'], ago: 60 * DAY, seen: true, labels: ['Viajes'] },
    // ---------- Trabajo: inbox ----------
    { account: 2, folder: 'inbox', from: person('Ana Beltrán', 'ana.beltran@clientea.example'), subject: 'Revisión del diseño de la landing', paragraphs: ['Hola Daniel,', 'Hemos revisado la propuesta y nos gusta mucho la dirección. Tenemos tres comentarios: 1) el titular es demasiado largo, 2) los iconos de la sección de beneficios deberían ser más sobrios y 3) falta la versión móvil del formulario.', '¿Podrías tenerlo para el miércoles?'], ago: 25 * MINUTE, labels: ['Clientes'], flagged: true, replies: [{ fromMe: true, after: 10 * MINUTE, paragraphs: ['Gracias Ana, tomo nota. El miércoles lo tienes sin falta.'], seen: true }, { after: 18 * MINUTE, paragraphs: ['Genial, mil gracias. Un detalle: cambiamos el color corporativo, te mando la guía de marca actualizada.'], attachments: [{ filename: 'guia-de-marca-v3.pdf', content_type: 'application/pdf', size: 3145728 }] }] },
    { account: 2, folder: 'inbox', from: person('Jira', 'jira@estudiopinazo.example'), subject: '[ATLAS-318] Error 500 al exportar informe', paragraphs: ['Marcos Soler te ha asignado la incidencia ATLAS-318.', 'Prioridad: Alta. Entorno: producción.'], ago: 1 * HOUR + 5 * MINUTE, labels: ['Proyecto Atlas'] },
    { account: 2, folder: 'inbox', from: person('Marcos Soler', 'marcos.soler@estudiopinazo.example'), subject: 'Planificación del sprint 24', paragraphs: ['Equipo, os dejo la propuesta para el sprint 24. Prioridades: exportación de informes, migración de la autenticación y deuda técnica del módulo de facturación.', 'Lo hablamos en la daily.'], ago: 3 * HOUR + 20 * MINUTE, seen: true, labels: ['Proyecto Atlas'], replies: [{ after: 40 * MINUTE, paragraphs: ['Yo añadiría la revisión de rendimiento de las consultas de informes.'], seen: true }, { fromMe: true, after: 1 * HOUR, paragraphs: ['De acuerdo con Laura. Lo meto como segunda prioridad.'], seen: true }] },
    { account: 2, folder: 'inbox', from: person('Facturación Cloud', 'billing@nubehost.example'), subject: 'Factura de noviembre: 142,38 €', paragraphs: ['Tu factura de noviembre está lista.'], ago: 9 * HOUR, labels: ['Facturas'], attachments: [{ filename: 'factura-nov-2026.pdf', content_type: 'application/pdf', size: 74752 }] },
    { account: 2, folder: 'inbox', from: person('Laura Ibáñez', 'laura.ibanez@estudiopinazo.example'), subject: 'Almuerzo de equipo el jueves', paragraphs: ['¿Os viene bien el jueves a las 14:00? Propongo el restaurante de siempre.'], ago: 1 * DAY + 2 * HOUR, seen: true },
    { account: 2, folder: 'inbox', from: person('Stripe', 'receipts@stripe.example'), subject: 'Pago recibido de Cliente B · 1.250,00 €', paragraphs: ['Has recibido un pago de 1.250,00 € el 26 de noviembre.'], ago: 1 * DAY + 5 * HOUR, seen: true, labels: ['Clientes', 'Facturas'] },
    { account: 2, folder: 'inbox', from: person('Smashing Weekly', 'news@smashing.example'), subject: 'Diseño de interfaces: 7 patrones de bandeja de entrada que funcionan', html: newsletter('Smashing Weekly', '#e8590c', 'Patrones de bandeja de entrada', [{ title: 'Densidad de información', text: 'Cuánto es demasiado: el compromiso entre filas compactas y legibilidad.', cta: 'Leer más' }, { title: 'Acciones al pasar el ratón', text: 'Cómo mostrar acciones rápidas sin llenar la interfaz de ruido.', cta: 'Leer más' }, { title: 'Deshacer en lugar de confirmar', text: 'Por qué un "Deshacer" bate a cualquier diálogo de confirmación.', cta: 'Leer más' }]), ago: 2 * DAY + 3 * HOUR, seen: true },
    { account: 2, folder: 'inbox', from: person('Javier Prieto', 'javier@clienteb.example'), subject: 'Contrato de mantenimiento 2027', paragraphs: ['Te adjunto el contrato para su revisión. Si todo está correcto, lo firmamos esta semana.'], ago: 3 * DAY + 2 * HOUR, labels: ['Clientes'], attachments: [{ filename: 'contrato-mantenimiento-2027.docx', content_type: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', size: 53248 }] },
    { account: 2, folder: 'inbox', from: person('Soporte Nubehost', 'soporte@nubehost.example'), subject: 'Re: Ticket #55120 · Latencia en el clúster', paragraphs: ['Hemos aplicado una corrección en el nodo afectado. Por favor, confirma si el problema persiste.'], ago: 4 * DAY, seen: true, replies: [{ fromMe: true, after: 3 * HOUR, paragraphs: ['Confirmado, ya va bien. Gracias.'], seen: true }] },
    { account: 2, folder: 'inbox', from: person('Recursos Humanos', 'rrhh@estudiopinazo.example'), subject: 'Calendario laboral 2027', paragraphs: ['Adjuntamos el calendario laboral del próximo año.'], ago: 5 * DAY, seen: true, attachments: [{ filename: 'calendario-2027.pdf', content_type: 'application/pdf', size: 81920 }] },
    { account: 2, folder: 'inbox', from: person('Notion', 'team@notion.example'), subject: 'Resumen semanal de tu espacio de trabajo', paragraphs: ['12 páginas editadas, 3 comentarios nuevos.'], ago: 6 * DAY, seen: true },
    { account: 2, folder: 'inbox', from: person('Beatriz Campos', 'beatriz@proveedor.example'), subject: 'Propuesta de colaboración', paragraphs: ['Buenos días Daniel, desde Campos & Co nos gustaría explorar una colaboración. ¿Tienes un hueco para una llamada de 20 minutos?'], ago: 8 * DAY, seen: true },
    { account: 2, folder: 'inbox', from: person('Eventos Tech', 'info@techsummit.example'), subject: 'Entradas Tech Summit 2027 · precio anticipado', html: newsletter('Tech Summit', '#364fc7', 'Precio anticipado hasta el 15 de diciembre', [{ title: 'Más de 60 ponentes', text: 'Arquitectura, IA aplicada, seguridad y producto.', cta: 'Ver programa' }]), ago: 10 * DAY, seen: true },
    { account: 2, folder: 'inbox', from: person('Gestoría Pérez', 'info@gestoriaperez.example'), subject: 'Modelo 303: tercer trimestre', paragraphs: ['Le recordamos que el plazo de presentación finaliza el 20 de octubre.'], ago: 410 * DAY, seen: true },
    // ---------- Trabajo: otros ----------
    { account: 2, folder: 'sent', from: ME_WORK, subject: 'Propuesta económica rediseño web', paragraphs: ['Adjunto la propuesta económica. Quedo atento a tus comentarios.'], ago: 2 * DAY + 1 * HOUR, seen: true, attachments: [{ filename: 'propuesta-rediseno.pdf', content_type: 'application/pdf', size: 540672 }] },
    { account: 2, folder: 'sent', from: ME_WORK, subject: 'Informe mensual de actividad', paragraphs: ['Os paso el informe de noviembre con las métricas principales.'], ago: 6 * DAY, seen: true },
    { account: 2, folder: 'drafts', from: ME_WORK, subject: 'Respuesta a Beatriz Campos', paragraphs: ['Hola Beatriz, gracias por escribir.'], ago: 7 * DAY, seen: true },
    { account: 2, folder: 'junk', from: person('SEO Barato', 'seo@posicionamiento-rapido.example'), subject: 'Primeros en Google en 24 horas', paragraphs: ['Garantizado o te devolvemos el dinero.'], ago: 3 * DAY, seen: true },
    { account: 2, folder: 'trash', from: person('Spam Corporativo', 'ventas@spamcorp.example'), subject: 'Oferta exclusiva para empresas', paragraphs: ['Reduce costes ya.'], ago: 5 * DAY, seen: true },
    { account: 2, folder: 'archive', from: person('Laura Ibáñez', 'laura.ibanez@estudiopinazo.example'), subject: 'Acta de la reunión de kick-off', paragraphs: ['Os dejo el acta de la reunión del lunes. Acuerdos principales: alcance cerrado, entregas quincenales y revisión semanal con el cliente.'], ago: 45 * DAY, seen: true, labels: ['Proyecto Atlas'], attachments: [{ filename: 'acta-kickoff.pdf', content_type: 'application/pdf', size: 61440 }] },
    { account: 2, folder: 'archive', from: person('Javier Prieto', 'javier@clienteb.example'), subject: 'Aprobación de la fase 1', paragraphs: ['Damos por aprobada la fase 1. Podéis facturar.'], ago: 70 * DAY, seen: true, labels: ['Clientes', 'Facturas'] },
];

const FILLER: [string, string, string][] = [
    ['Mercado Local', 'compras@mercadolocal.example', 'Tu cesta semanal está lista'],
    ['Gimnasio Fénix', 'info@gimnasiofenix.example', 'Nuevo horario de clases dirigidas'],
    ['Telefonía Vía', 'facturas@telefoniavia.example', 'Tu factura de móvil y fibra'],
    ['Club de Lectura', 'club@lecturas.example', 'Próximo libro: "Los días del cielo"'],
    ['Renfe Avisos', 'avisos@renfe.example', 'Cambios en tu billete Madrid-Valencia'],
    ['Soporte Cuenta', 'seguridad@servicio.example', 'Nuevo inicio de sesión detectado'],
    ['Clínica Dental Sol', 'citas@clinicasol.example', 'Recordatorio de tu cita de revisión'],
    ['Asociación de Vecinos', 'vecinos@barrio.example', 'Convocatoria de la reunión de diciembre'],
];

SEEDS.push(
    ...FILLER.map(
        ([name, email, subject], i): Seed => ({
            account: i % 3 === 0 ? 2 : 1,
            folder: 'inbox',
            from: person(name, email),
            subject,
            paragraphs: ['Este es un mensaje automático con información sobre tu cuenta.', 'Si no esperabas este correo, puedes ignorarlo.'],
            ago: (15 + i * 6) * DAY,
            seen: i % 4 !== 0,
        }),
    ),
    ...FILLER.map(
        ([name, email, subject], i): Seed => ({
            account: i % 2 === 0 ? 1 : 2,
            folder: 'archive',
            from: person(name, email),
            subject: `Archivado: ${subject}`,
            paragraphs: ['Mensaje antiguo ya gestionado.'],
            ago: (80 + i * 9) * DAY,
            seen: true,
        }),
    ),
);

/** Builds the initial mock dataset: 2 accounts, labels and ~60 conversations. */
export function buildMockState(now: number = Date.now()): MockState {
    const accounts: Account[] = [
        { id: 1, name: 'Personal', email: ME_PERSONAL.email, color: '#1a73e8', incoming_driver: 'imap', outgoing_driver: 'smtp', last_synced_at: new Date(now - 2 * MINUTE).toISOString(), last_error: null },
        { id: 2, name: 'Trabajo', email: ME_WORK.email, color: '#188038', incoming_driver: 'imap', outgoing_driver: 'smtp', last_synced_at: new Date(now - 2 * MINUTE).toISOString(), last_error: null },
    ];

    const folders: Folder[] = [];
    let folderId = 1;
    const roleNames: [FolderRole, string, string][] = [
        ['inbox', 'INBOX', 'Recibidos'],
        ['sent', 'Sent', 'Enviados'],
        ['drafts', 'Drafts', 'Borradores'],
        ['trash', 'Trash', 'Papelera'],
        ['junk', 'Junk', 'Spam'],
        ['archive', 'Archive', 'Archivo'],
    ];
    const labelNames: Record<number, string[]> = { 1: ['Facturas', 'Viajes'], 2: ['Proyecto Atlas', 'Clientes', 'Facturas'] };
    for (const account of accounts) {
        for (const [role, path, name] of roleNames) {
            folders.push({ id: folderId++, account_id: account.id, path, name, role, total_count: 0, unseen_count: 0 });
        }
        for (const label of labelNames[account.id]) {
            folders.push({ id: folderId++, account_id: account.id, path: `Labels/${label}`, name: label, role: null, total_count: 0, unseen_count: 0 });
        }
    }
    const folderOf = (account: number, role: FolderRole) => folders.find((f) => f.account_id === account && f.role === role)!.id;
    const labelOf = (account: number, name: string) => folders.find((f) => f.account_id === account && f.role === null && f.name === name)!.id;

    const messages: MockMessage[] = [];
    let id = 1;
    const addMessage = (seed: Seed, partial: Partial<MockMessage> & { date: number; html: string; from: MailAddress; seen: boolean }, threadKey: string, subject: string) => {
        const me = seed.account === 1 ? ME_PERSONAL : ME_WORK;
        const isOutgoing = partial.from.email === me.email;
        const html = partial.html;
        const attachments = (partial.attachments ?? []).map((a, index) => ({ ...a, index, inline: false }));
        messages.push({
            id: id++,
            account_id: seed.account,
            folder_id: isOutgoing && seed.folder === 'inbox' ? folderOf(seed.account, 'sent') : folderOf(seed.account, seed.folder),
            thread_key: threadKey,
            subject,
            from: partial.from,
            to: isOutgoing ? [seed.from.email === me.email ? me : seed.from] : [me],
            cc: seed.account === 2 && seed.labels?.includes('Proyecto Atlas') && !isOutgoing ? [person('Laura Ibáñez', 'laura.ibanez@estudiopinazo.example')] : [],
            date: new Date(partial.date).toISOString(),
            is_seen: partial.seen,
            is_flagged: false,
            html,
            text: stripHtml(html),
            attachments,
            label_ids: (seed.labels ?? []).map((l) => labelOf(seed.account, l)),
        });
        return messages[messages.length - 1];
    };

    SEEDS.forEach((seed, i) => {
        const threadKey = `mock-thread-${i + 1}`;
        const baseDate = now - seed.ago;
        const first = addMessage(
            seed,
            {
                date: baseDate,
                from: seed.from,
                html: seed.html ?? plainHtml(seed.paragraphs ?? []),
                seen: seed.seen ?? false,
                attachments: seed.attachments?.map((a) => ({ ...a, index: 0, inline: false })),
            },
            threadKey,
            seed.subject,
        );
        first.is_flagged = !!seed.flagged;
        // Replies are later in time than the first message; the seed's `ago` is the date of the first one,
        // so for threads the list row ends up showing the newest reply.
        for (const reply of seed.replies ?? []) {
            const me = seed.account === 1 ? ME_PERSONAL : ME_WORK;
            addMessage(
                seed,
                {
                    date: baseDate + reply.after,
                    from: reply.fromMe ? me : seed.from,
                    html: plainHtml(reply.paragraphs),
                    seen: reply.seen ?? false,
                    attachments: reply.attachments?.map((a) => ({ ...a, index: 0, inline: false })),
                },
                threadKey,
                seed.subject.startsWith('Re:') ? seed.subject : `Re: ${seed.subject}`,
            );
        }
    });

    return { accounts, folders: recount(folders, messages), messages, nextId: id };
}

/** Recompute total/unseen counters from the messages (roles count messages in that folder). */
export function recount(folders: Folder[], messages: MockMessage[]): Folder[] {
    return folders.map((folder) => {
        const inFolder = messages.filter((m) => (folder.role === null ? m.label_ids.includes(folder.id) : m.folder_id === folder.id));
        return { ...folder, total_count: inFolder.length, unseen_count: inFolder.filter((m) => !m.is_seen).length };
    });
}
