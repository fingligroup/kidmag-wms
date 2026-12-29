import React, { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Alert, Box, Button, Chip, CssBaseline, IconButton, LinearProgress, Paper, Snackbar, TextField, ThemeProvider, Typography, createTheme } from '@mui/material';
import ArrowForward from '@mui/icons-material/ArrowForward';
import AssignmentOutlined from '@mui/icons-material/AssignmentOutlined';
import CheckCircleOutline from '@mui/icons-material/CheckCircleOutline';
import ErrorOutline from '@mui/icons-material/ErrorOutline';
import GridViewRounded from '@mui/icons-material/GridViewRounded';
import HistoryOutlined from '@mui/icons-material/HistoryOutlined';
import Inventory2Outlined from '@mui/icons-material/Inventory2Outlined';
import LocalShippingOutlined from '@mui/icons-material/LocalShippingOutlined';
import LogoutOutlined from '@mui/icons-material/LogoutOutlined';
import MenuRounded from '@mui/icons-material/MenuRounded';
import ScienceOutlined from '@mui/icons-material/ScienceOutlined';
import SettingsOutlined from '@mui/icons-material/SettingsOutlined';
import Sync from '@mui/icons-material/Sync';
import WarehouseOutlined from '@mui/icons-material/WarehouseOutlined';
import '@fontsource/manrope/cyrillic-400.css';
import '@fontsource/manrope/cyrillic-700.css';
import '@fontsource/manrope/latin-400.css';
import '@fontsource/manrope/latin-700.css';
import { Orders, Lists, Settings, Exchange, Issues, WorkspaceDialog, sheetPrint, date } from './screens';
import { Journal } from './journal';
import './warehouse.css';

const theme = createTheme({
    palette: { primary: { main: '#315bdb' }, background: { default: '#f5f7fb' }, text: { primary: '#18243b', secondary: '#59677e' } },
    shape: { borderRadius: 10 },
    typography: {
        fontFamily: 'Manrope, Segoe UI, sans-serif',
        h4: { fontWeight: 700, letterSpacing: '-.045em' },
        h6: { fontWeight: 700, letterSpacing: '-.025em' },
        button: { textTransform: 'none', fontWeight: 700 },
    },
    components: { MuiButton: { defaultProps: { disableElevation: true } }, MuiPaper: { defaultProps: { elevation: 0 } } },
});
const sections = [
    ['overview', 'Сводка', GridViewRounded], ['orders', 'Заказы', Inventory2Outlined],
    ['lists', 'Сборочные листы', AssignmentOutlined], ['issues', 'Исключения', ErrorOutline],
    ['settings', 'Настройки', SettingsOutlined],
    ['journal', 'Журнал', HistoryOutlined],
];
const sectionFromHash = () => sections.some(([id]) => id === location.hash.slice(1)) ? location.hash.slice(1) : 'overview';

async function api(path, method = 'GET', body) {
    const csrf = document.querySelector('meta[name=csrf-token]');
    const response = await fetch('/wms/' + path, {
        method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf.content },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    const data = await response.json();
    if (!response.ok) {
        const error = new Error(Object.values(data.errors ?? {})[0]?.[0] ?? data.message ?? 'Ошибка запроса');
        error.status = response.status;
        throw error;
    }
    if (data.csrf) csrf.content = data.csrf;
    return data;
}

function Brand() {
    return <div className="brand"><div className="brand-icon"><WarehouseOutlined /></div><div><strong>KidMag</strong><small>WMS</small></div></div>;
}

function App() {
    const [hashPage, setPage] = useState(sectionFromHash);
    const [workspace, setWorkspace] = useState(null);
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState(null);
    const [modal, setModal] = useState(null);
    const [mobile, setMobile] = useState(false);

    function navigate(id) {
        location.hash = id;
        setMobile(false);
    }

    async function refresh() {
        try {
            setWorkspace(await api('workspace'));
        } catch (error) {
            if (error.status !== 401) throw error;
            setWorkspace(null);
        }
    }

    useEffect(() => {
        const updatePage = () => setPage(sectionFromHash());
        window.addEventListener('hashchange', updatePage);
        refresh().catch(error => setNotice({ error: true, text: error.message })).finally(() => setLoading(false));
        return () => window.removeEventListener('hashchange', updatePage);
    }, []);

    useEffect(() => {
        if (!workspace || busy) return;
        const timer = setInterval(() => {
            if (!document.hidden) refresh().catch(() => {});
        }, 5000);
        return () => clearInterval(timer);
    }, [Boolean(workspace), busy]);

    async function run(action) {
        if (busy) return;
        setBusy(true);
        try { await action(); }
        catch (error) { setNotice({ error: true, text: error.message }); }
        finally { setBusy(false); }
    }

    const flash = text => setNotice({ text });
    const notification = <Snackbar open={Boolean(notice)} sx={{ zIndex: 1600 }} autoHideDuration={notice?.error ? null : 7000} onClose={() => setNotice(null)}>
        {notice && <Alert severity={notice.error ? 'error' : 'success'} onClose={() => setNotice(null)}>{notice.text}</Alert>}
    </Snackbar>;

    if (loading) return <LinearProgress />;
    if (!workspace) return <>
        <div className="login"><Paper className="login-card">
            <Brand />
            <Typography variant="h4" component="h1">Вход в WMS</Typography>
            <Typography color="text.secondary">Используйте учётную запись менеджера склада.</Typography>
            <Box component="form" onSubmit={event => {
                event.preventDefault();
                const fields = Object.fromEntries(new FormData(event.currentTarget));
                run(async () => { await api('login', 'POST', fields); await refresh(); });
            }} className="form">
                <TextField name="email" label="Логин" type="email" autoComplete="username" required />
                <TextField name="password" label="Пароль" type="password" autoComplete="current-password" required />
                <Button type="submit" variant="contained" size="large" disabled={busy}>Войти</Button>
            </Box>
        </Paper></div>
        {notification}
    </>;

    const page = hashPage === 'journal' && !workspace.journal_enabled ? 'settings' : hashPage;
    const visibleSections = workspace.journal_enabled ? sections : sections.filter(([id]) => id !== 'journal');
    const orders = workspace.orders;
    const completed = orders.filter(order => ['done', 'simulated'].includes(order.status));
    const selectedSheet = workspace.lists.find(list => list.id === modal?.listId);
    const print = selectedSheet && sheetPrint(selectedSheet);
    const context = { api, run, refresh, setModal, busy, flash, navigate, workspace };
    const sync = () => run(async () => {
        const result = await api('sync', 'POST');
        await refresh();
        const summary = result.simulated ? 'Тестовый режим. Запросы к Ozon записаны в журнал.'
            : 'Обработано отправлений: ' + result.updated;
        setNotice({ error: result.errors.length > 0, text: [summary, ...result.errors].join(' · ') });
    });

    return <>
        <div className="shell">
            <aside className={mobile ? 'sidebar open' : 'sidebar'}>
                <Brand />
                <nav aria-label="Разделы WMS">
                    {visibleSections.map(([id, label, Icon]) => <Button key={id} href={'#' + id}
                        className={page === id ? 'nav-item active' : 'nav-item'} aria-current={page === id ? 'page' : undefined}
                        startIcon={<Icon />} onClick={() => setMobile(false)}>{label}</Button>)}
                </nav>
                <div className="sidebar-bottom">
                    <div className="avatar">М</div><div><strong>{workspace.user}</strong><small>Менеджер WMS</small></div>
                    <IconButton title="Выйти" aria-label="Выйти" onClick={() => run(async () => {
                        await api('logout', 'POST'); setWorkspace(null);
                    })}><LogoutOutlined fontSize="small" /></IconButton>
                </div>
            </aside>

            <div className="main">
                <header className="topbar">
                    <div className="topbar-location">
                        <IconButton className="menu-toggle" aria-label="Открыть меню" onClick={() => setMobile(!mobile)}><MenuRounded /></IconButton>
                        <WarehouseOutlined fontSize="small" /><span>Управление складом</span>
                    </div>
                    {workspace.test_mode && <Chip icon={<ScienceOutlined />} label="Тестовый режим" className="mode-chip" onClick={() => navigate('settings')} />}
                </header>
                <main>
                    {busy && <LinearProgress className="busy-indicator" />}
                    <header className="page-heading">
                        <div>
                            <Typography variant="h4" component="h1">{sections.find(([id]) => id === page)[1]}</Typography>
                            {page === 'overview' && <Typography color="text.secondary">Заказы маркетплейсов и ход сборки на складе</Typography>}
                        </div>
                        {['overview', 'orders'].includes(page) && <Button startIcon={<Sync />} variant="outlined" disabled={busy} onClick={sync}>Обновить из Ozon</Button>}
                    </header>
                    {page === 'overview' && <>
                        <div className="metrics">
                            {[
                                ['Сборочных листов', workspace.lists.length, AssignmentOutlined, 'blue', 'lists'],
                                ['Заказов', orders.length, Inventory2Outlined, 'purple', 'orders'],
                                ['Собрано', completed.length, CheckCircleOutline, 'green', 'lists'],
                                ['Товар не найден', orders.filter(r => r.issue === 'Товар не найден').length, ErrorOutline, 'amber', 'issues'],
                                ['Брак', orders.filter(r => r.issue === 'Брак').length, ErrorOutline, 'red', 'issues'],
                                ['Отмены маркетплейсов', orders.filter(r => r.status === 'canceled').length, LocalShippingOutlined, 'red', 'issues'],
                            ].map(([label, count, Icon, tint, id]) => <Paper key={label} component="button" className="metric" onClick={() => navigate(id)}>
                                <div className={'metric-icon ' + tint}><Icon /></div><span>{label}</span><strong>{count}</strong>
                            </Paper>)}
                        </div>
                        <Exchange workspace={workspace} />
                        <Typography variant="h6" sx={{ my: 2 }}>Прогресс по листам</Typography>
                        <Lists context={context} />
                        <Paper className="panel events">
                            <div className="panel-header"><Typography variant="h6">События ТСД</Typography></div>
                            {workspace.events.length === 0 && <p className="empty">События появятся, когда кладовщик начнёт сборку.</p>}
                            {workspace.events.map(event => <div className="event" key={event.id}>
                                <span className="event-dot" /><strong>№{event.posting}</strong><span>{event.description}</span>
                                <time>{date(event.created_at)}</time>
                            </div>)}
                        </Paper>
                    </>}
                    {page === 'orders' && <Paper className="panel"><Orders rows={orders} context={context} selectable /></Paper>}
                    {page === 'lists' && <Lists context={context} />}
                    {page === 'issues' && <Issues rows={orders} context={context} />}
                    {page === 'settings' && <Settings context={context} />}
                    {page === 'journal' && <Journal api={api} />}
                </main>
            </div>
        </div>
        {print && <div className="print-only">{print}</div>}
        <WorkspaceDialog context={context} modal={modal} print={print} />
        {notification}
    </>;
}

createRoot(document.getElementById('root')).render(<ThemeProvider theme={theme}><CssBaseline /><App /></ThemeProvider>);
