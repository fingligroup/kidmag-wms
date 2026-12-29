import React, { useEffect, useRef, useState } from 'react';
import { Alert, Box, Button, Checkbox, Chip, Dialog, DialogActions, DialogContent, DialogTitle, FormControlLabel, IconButton, MenuItem, Paper, Switch, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Tooltip, Typography } from '@mui/material';
import Close from '@mui/icons-material/Close';
import Add from '@mui/icons-material/Add';
import PrintOutlined from '@mui/icons-material/PrintOutlined';
import HistoryOutlined from '@mui/icons-material/HistoryOutlined';
import ScienceOutlined from '@mui/icons-material/ScienceOutlined';
import Search from '@mui/icons-material/Search';
import NetworkCheckOutlined from '@mui/icons-material/NetworkCheckOutlined';
import JsBarcode from 'jsbarcode';

const states = {
    withdrawn: ['Снято с листа', 'red'],
    new: ['Ожидает сборки', 'blue'], assigned: ['В сборочном листе', 'blue'], working: ['В работе', 'amber'],
    done: ['Собрано', 'green'], simulated: ['Тестовая сборка', 'purple'], issue: ['Проблема на складе', 'red'],
    deferred: ['Отложено', 'amber'], canceled: ['Отменено Ozon', 'red'],
};
const formatter = new Intl.DateTimeFormat('ru', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
export const date = value => value ? formatter.format(new Date(value.replace(' ', 'T') + 'Z')) : '—';

function Status({ value }) {
    const [label, color] = states[value] ?? [value, 'blue'];
    return <Chip className={'status ' + color} size="small" label={label} />;
}

function Barcode({ value }) {
    const svg = useRef(null);
    useEffect(() => {
        JsBarcode(svg.current, value, { format: 'CODE128', height: 36, width: 1.65, margin: 4, fontSize: 13 });
    }, [value]);
    return <svg ref={svg} aria-label={value} role="img" />;
}

function Grid({ headers, children }) {
    return <TableContainer><Table size="small" className="warehouse-grid">
        <TableHead><TableRow>{headers.map((title, i) => <TableCell key={i}>{title}</TableCell>)}</TableRow></TableHead>
        <TableBody>{children}</TableBody>
    </Table></TableContainer>;
}

const deliveryLabel = type => type === 'realFBS' ? 'realFBS · отдельный курьер' : 'FBS';
const today = () => new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Moscow' });
const pickDate = list => (list.pick_date || list.created_at.slice(0, 10)).split('-').reverse().join('.');
const finished = ['done', 'simulated', 'withdrawn', 'issue', 'canceled'];

function itemCells(order, draft = false) {
    return order.products.map((product, index) => <TableRow key={order.id + '-' + index}>
        {!draft && <TableCell><Barcode value={'L' + order.list_id + '-' + order.id} />
            {['issue', 'canceled', 'withdrawn'].includes(order.status) && <strong className="blocked">{states[order.status][0]}</strong>}
        </TableCell>}
        <TableCell>{order.posting}<small>{product.quantity} шт.</small></TableCell>
        <TableCell><Photo product={product} /></TableCell>
        <TableCell>{product.article || '—'}<small>{product.name}</small></TableCell>
        <TableCell>{product.oneArticle || '—'}<small>{product.oneName || '—'}</small></TableCell>
        <TableCell>Ozon · {order.account}<small>{order.entity || '—'}</small></TableCell>
        <TableCell>{date(order.deadline)}</TableCell>
        {draft && <TableCell><Status value={order.status} /></TableCell>}
    </TableRow>);
}

function Photo({ product }) {
    return product.photo ? <img className="thumb" src={product.photo} alt={product.name} referrerPolicy="no-referrer" />
        : <small>Нет изображения</small>;
}

export function sheetPrint(list) {
    return <article className="print-sheet">
        <div className="panel-header"><div>
            <h1>Сборочный лист №{list.id} · версия 1</h1>
            <p>Дата сборки {pickDate(list)}</p>
            <p>Тип доставки <strong>{deliveryLabel(list.delivery)}</strong></p>
        </div><Barcode value={'L' + list.id} /></div>
        <Grid headers={['Код строки', 'Отправление', 'Изображение', 'Артикул маркетплейса', 'Артикул и название 1С', 'Кабинет и юрлицо', 'Срок отгрузки']}>
            {list.rows.map(row => itemCells({ ...row, list_id: list.id }))}
        </Grid>
    </article>;
}

function Filter({ label, value, options, change }) {
    return <TextField select size="small" label={label} value={value} onChange={event => change(event.target.value)} sx={{ minWidth: 150 }}>
        <MenuItem value="">Все</MenuItem>
        {options.map(([id, name]) => <MenuItem key={id} value={id}>{name}</MenuItem>)}
    </TextField>;
}

export function Orders({ rows, context }) {
    const { workspace, setModal } = context;
    const [excluded, setExcluded] = useState([]);
    const [search, setSearch] = useState('');
    const [status, setStatus] = useState('');
    const [platform, setPlatform] = useState('');
    const [account, setAccount] = useState('');
    const [category, setCategory] = useState('');
    const [delivery, setDelivery] = useState('FBS');
    const [day, setDay] = useState(today);
    const categories = [...new Set(rows.flatMap(row => row.products.map(p => p.category)).filter(Boolean))];
    const matches = rows.filter(row => {
        const words = [row.posting, row.account, ...row.products.flatMap(p => [p.name, p.article, p.oneName, p.oneArticle, p.barcode])];
        return row.delivery === delivery && (!platform || platform === 'Ozon') && (!account || row.account_id === account)
            && (!category || row.products.some(p => p.category === category)) && (!status || row.status === status)
            && words.join(' ').toLowerCase().includes(search.trim().toLowerCase());
    });
    const eligible = matches.filter(row => row.status === 'new' && !row.deleted_at);
    const chosen = eligible.filter(row => !excluded.includes(row.id));
    const check = (ids, checked) => setExcluded(previous => checked ? previous.filter(id => !ids.includes(id)) : [...new Set([...previous, ...ids])]);
    return <>
        <div className="panel-header toolbar">
            {['FBS', 'realFBS'].map(type => <Button key={type} variant={delivery === type ? 'contained' : 'outlined'}
                onClick={() => setDelivery(type)}>{type}</Button>)}
            <TextField size="small" type="date" label="Дата сборки" value={day} onChange={e => setDay(e.target.value)} slotProps={{ inputLabel: { shrink: true } }} />
            <Filter label="Площадка" value={platform} options={[['Ozon', 'Ozon']]} change={setPlatform} />
            <Filter label="Кабинет" value={account} options={workspace.accounts.map(a => [a.id, a.name])} change={setAccount} />
            <Filter label="Категория" value={category} options={categories.map(c => [c, c])} change={setCategory} />
            <Filter label="Статус" value={status} options={Object.entries(states).filter(([id]) => id !== 'withdrawn').map(([id, [label]]) => [id, label])} change={setStatus} />
            <TextField size="small" value={search} onChange={e => setSearch(e.target.value)} placeholder="Заказ, товар или артикул"
                slotProps={{ input: { startAdornment: <Search color="action" sx={{ mr: 1 }} /> } }} />
        </div>
        <div className="panel-header">
            <span>К выпуску {chosen.length} из {matches.length} заказов</span>
            <div><Button onClick={() => setModal({ repeat: delivery })}>Добавить ранее выданные</Button>
                <Button variant="contained" disabled={!day || !chosen.length || chosen.length > 100}
                    onClick={() => setModal({ draft: { rows: chosen, pick_date: day, delivery } })}>Собрать</Button></div>
        </div>
        {chosen.length > 100 && <p className="empty">Выберите до 100 отправлений на лист.</p>}
        <Grid headers={[<Checkbox checked={eligible.length > 0 && chosen.length === eligible.length}
            indeterminate={chosen.length > 0 && chosen.length < eligible.length} disabled={!eligible.length}
            onChange={(_, checked) => check(eligible.map(row => row.id), checked)}
            slotProps={{ input: { 'aria-label': 'Выбрать все доступные заказы' } }} />,
            'Отправление', 'Изображение', 'Маркетплейс', '1С', 'Площадка и кабинет', 'Срок отгрузки', 'Статус']}>
            {matches.map(order => <TableRow key={order.id} hover>
                <TableCell padding="checkbox"><Checkbox disabled={!eligible.includes(order)} checked={chosen.includes(order)}
                    onChange={(_, checked) => check([order.id], checked)} slotProps={{ input: { 'aria-label': 'Выбрать заказ ' + order.posting } }} /></TableCell>
                <TableCell><Button onClick={() => setModal({ order })}>{order.posting}</Button>{order.list_id && <small>Лист №{order.list_id}</small>}</TableCell>
                <TableCell>{order.products.map((p, i) => <Photo key={i} product={p} />)}</TableCell>
                <TableCell>{order.products.map((p, i) => <div key={i}>{p.name}<small>{p.article || '—'} · {p.quantity} шт.</small></div>)}</TableCell>
                <TableCell>{order.products.map((p, i) => <div key={i}>{p.oneName || '—'}<small>{p.oneArticle || '—'}</small></div>)}</TableCell>
                <TableCell>Ozon<small>{order.account}</small></TableCell>
                <TableCell>{date(order.deadline)}</TableCell><TableCell><Status value={order.status} /></TableCell>
            </TableRow>)}
        </Grid>
        {!matches.length && <p className="empty">По фильтрам ничего не найдено.</p>}
    </>;
}

export function Lists({ context: { workspace, setModal } }) {
    return <Paper className="panel">
        <Grid headers={['Лист', 'Тип доставки', 'Дата сборки', 'Статус', 'Собрано', 'Действия']}>
            {workspace.lists.map(list => {
                const rows = list.rows;
                const count = rows.filter(order => ['simulated', 'done'].includes(order.status)).length;
                const status = rows.every(r => finished.includes(r.status)) ? 'Обработан'
                    : rows.some(r => r.status !== 'assigned') ? 'Сборка началась' : 'Ожидает сборки';
                return <TableRow key={list.id}><TableCell>№{list.id} · версия 1</TableCell>
                    <TableCell>{deliveryLabel(list.delivery)}</TableCell><TableCell>{pickDate(list)}</TableCell>
                    <TableCell>{status}</TableCell><TableCell>{count} из {rows.length}
                        {['working', 'deferred', 'issue', 'canceled', 'withdrawn'].map(key => {
                            const n = rows.filter(row => row.status === key).length;
                            return n ? <small key={key}>{states[key][0]} · {n}</small> : null;
                        })}</TableCell>
                    <TableCell><Button onClick={() => setModal({ detail: list.id })}>Открыть</Button>
                        <Button onClick={() => setModal({ listId: list.id })}>Печатная форма</Button>
                        {list.can_delete && <Button color="error" onClick={() => setModal({ removeList: list.id })}>Удалить</Button>}</TableCell>
                </TableRow>;
            })}
        </Grid>
        {!workspace.lists.length && <p className="empty">Выпустите первый лист в разделе «Заказы».</p>}
    </Paper>;
}

export function Exchange({ workspace }) {
    return <Paper className="panel">
        <div className="panel-header"><Typography variant="h6">Обмен с маркетплейсами</Typography></div>
        <Grid headers={['Площадка', 'Кабинет', 'Заказов', 'Обмен', 'Последняя загрузка']}>
            {workspace.accounts.map(a => <TableRow key={a.id}><TableCell>Ozon</TableCell><TableCell>{a.name}</TableCell>
                <TableCell>{workspace.orders.filter(row => row.account_id === a.id).length}</TableCell>
                <TableCell>{a.sync_error || (a.synced_at ? 'Доступен' : a.has_key ? 'Ожидает загрузки' : 'Демо')}</TableCell>
                <TableCell>{date(a.synced_at)}</TableCell></TableRow>)}
        </Grid>
    </Paper>;
}

export function missing(row) {
    const labels = { photo: 'Изображение', article: 'Артикул маркетплейса', oneName: 'Название 1С',
        oneArticle: 'Артикул 1С', barcode: 'Штрихкод' };
    const fields = Object.keys(labels).filter(key => row.products.some(p => !p[key])).map(key => labels[key]);
    if (!row.entity) fields.push('Юрлицо');
    if (!row.deadline) fields.push('Срок отгрузки');
    if (row.deleted_at) fields.push('Кабинет удалён');
    return fields;
}

export function Issues({ rows, context: { setModal } }) {
    const [attention, setAttention] = useState(false);
    const invalid = rows.filter(row => row.status === 'new' && missing(row).length);
    const problems = rows.filter(row => ['issue', 'deferred', 'canceled'].includes(row.status));
    const items = attention ? problems : invalid;
    return <Paper className="panel">
        <div className="panel-header toolbar">
            <Button variant={!attention ? 'contained' : 'outlined'} onClick={() => setAttention(false)}>Проблемные отправления · {invalid.length}</Button>
            <Button variant={attention ? 'contained' : 'outlined'} onClick={() => setAttention(true)}>Требуют внимания · {problems.length}</Button>
        </div>
        <Grid headers={['Отправление', 'Товар', attention ? 'Причина' : 'Недостающие данные', attention ? 'Исходный лист' : 'Статус', 'Действия']}>
            {items.map(row => <TableRow key={row.id}><TableCell>{row.posting}</TableCell>
                <TableCell>{row.products.map(p => p.name).join(', ')}</TableCell>
                <TableCell>{attention ? row.issue || states[row.status][0] : missing(row).join(', ')}</TableCell>
                <TableCell>{attention ? row.list_id ? <Button onClick={() => setModal({ detail: row.list_id })}>Лист №{row.list_id}</Button> : '—' : 'Ожидает исправления'}</TableCell>
                <TableCell><Button onClick={() => setModal({ order: row })}>{attention ? 'Открыть заказ' : 'Ввести данные'}</Button></TableCell>
            </TableRow>)}
        </Grid>
        {!items.length && <p className="empty">В этом разделе пока нет отправлений.</p>}
    </Paper>;
}


const deploymentMessages = {
    queued: 'Обновление запланировано. Планировщик проверяет задания каждую минуту.',
    running: 'Обновление выполняется.',
    current: 'Установлена последняя версия.',
    updated: 'Новая версия установлена. Обновите страницу.',
    failed: 'Обновление прервано. Подробности в журнале на сервере.',
};

function DismissibleDialogTitle({ children, onClose }) {
    return <DialogTitle component="div" sx={{ display: 'flex', alignItems: 'flex-start', gap: 1 }}>
        <Box component="span" sx={{ flex: 1, minWidth: 0, overflowWrap: 'anywhere' }}>{children}</Box>
        <IconButton type="button" aria-label="Закрыть окно" onClick={onClose} sx={{ mr: -1, mt: -0.5, flexShrink: 0 }}>
            <Close />
        </IconButton>
    </DialogTitle>;
}

function DeploymentSettings({ api, busy, run }) {
    const [deployment, setDeployment] = useState(null);
    const [unavailable, setUnavailable] = useState(false);
    const [confirm, setConfirm] = useState(false);
    const pending = ['queued', 'running'].includes(deployment?.status);

    useEffect(() => {
        let mounted = true;
        let timer;
        async function poll() {
            try {
                const result = await api('deployment');
                if (mounted) {
                    setDeployment(result);
                    setUnavailable(false);
                }
            } catch {
                if (mounted) setUnavailable(true);
            } finally {
                if (mounted) timer = setTimeout(poll, 5000);
            }
        }
        poll();
        return () => { mounted = false; clearTimeout(timer); };
    }, [api]);

    return <Paper className="panel" sx={{ p: 2.5 }}>
        <Typography variant="h6" component="h2">Обновление WMS</Typography>
        <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>
            Установленная версия {deployment?.version ?? '—'}
        </Typography>
        {unavailable && <Alert severity="warning" sx={{ mb: 2 }}>
            Статус обновления пока недоступен. Запрос будет повторён автоматически.
        </Alert>}
        {!unavailable && deployment && !deployment.ready && <Alert severity="warning" sx={{ mb: 2 }}>
            Планировщик ISPmanager не запускался последние три минуты. Проверьте задание на сервере.
        </Alert>}
        {deploymentMessages[deployment?.status] && <Alert role="status" sx={{ mb: 2 }}
            severity={deployment.status === 'failed' ? 'error' : 'info'}>
            {deploymentMessages[deployment.status]}
        </Alert>}
        <Button variant="contained" disabled={busy || pending || unavailable || !deployment?.ready}
            onClick={() => setConfirm(true)}>Обновить из Git</Button>
        {deployment?.status === 'updated' && <Button onClick={() => location.reload()}>Обновить страницу</Button>}
        <Dialog open={confirm} onClose={() => setConfirm(false)}>
            <DismissibleDialogTitle onClose={() => setConfirm(false)}>Запустить обновление WMS?</DismissibleDialogTitle>
            <DialogContent>На время применения обновления WMS и API терминалов могут стать недоступны.</DialogContent>
            <DialogActions>
                <Button onClick={() => setConfirm(false)}>Отмена</Button>
                <Button disabled={busy || pending || unavailable || !deployment?.ready} onClick={() => {
                    setConfirm(false);
                    run(async () => {
                        const result = await api('deployment', 'POST');
                        setDeployment(previous => ({ ...previous, status: result.status }));
                    });
                }}>Запустить обновление</Button>
            </DialogActions>
        </Dialog>
    </Paper>;
}

export function Settings({ context: { workspace, api, setModal, busy, run, refresh, flash } }) {
    const catalog = workspace.catalog;
    const [url, setUrl] = useState(catalog.catalog_url);
    const [orderSyncDraft, setOrderSyncDraft] = useState(null);
    const orderSyncInterval = orderSyncDraft ?? workspace.orders_sync_interval;
    const changed = url.trim() !== catalog.catalog_url;
    return <div className="settings-stack">
        {workspace.git_updates && <DeploymentSettings api={api} busy={busy} run={run} />}
        <Paper className="panel setting">
            <div className="setting-icon purple"><ScienceOutlined /></div>
            <div className="setting-text">
                <Typography variant="h6" component="h2">Тестовый режим</Typography>
                <Typography color="text.secondary">WMS читает данные из API. Запросы на изменение записываются в журнал на сервере.</Typography>
                <code>storage/logs/marketplace-test.log</code>
            </div>
            <FormControlLabel label={workspace.test_mode ? 'Включён' : 'Выключен'} labelPlacement="start"
                control={<Switch checked={workspace.test_mode} disabled={busy} slotProps={{ input: { 'aria-label': 'Тестовый режим' } }}
                    onChange={event => {
                        if (!event.target.checked) { setModal({ disableTest: true }); return; }
                        run(async () => { await api('settings', 'PUT', { test_mode: true }); await refresh(); flash('Тестовый режим включён.'); });
                    }} />} />
        </Paper>
        <Paper className="panel setting">
            <div className="setting-icon blue"><HistoryOutlined /></div>
            <div className="setting-text">
                <Typography variant="h6" component="h2">Журнал</Typography>
                <Typography color="text.secondary">Показывать раздел с действиями на складе и запросами к внешним системам.</Typography>
            </div>
            <FormControlLabel label={workspace.journal_enabled ? 'Включён' : 'Выключен'} labelPlacement="start"
                control={<Switch checked={workspace.journal_enabled} disabled={busy} slotProps={{ input: { 'aria-label': 'Журнал' } }}
                    onChange={event => {
                        const enabled = event.target.checked;
                        run(async () => {
                            await api('settings/journal', 'PUT', { journal_enabled: enabled });
                            await refresh();
                            flash(enabled ? 'Журнал включён.' : 'Журнал выключен.');
                        });
                    }} />} />
        </Paper>
        <Paper className="panel" sx={{ p: 2.5 }}>
            <Typography variant="h6" component="h2" sx={{ mb: 2 }}>Автообновление заказов</Typography>
            <Box component="form" sx={{ display: 'flex', flexWrap: 'wrap', gap: 1.5 }} onSubmit={event => {
                event.preventDefault();
                run(async () => {
                    await api('settings/order-sync', 'PUT', { interval: Number(orderSyncInterval) });
                    await refresh();
                    setOrderSyncDraft(null);
                    flash('Интервал обновления заказов сохранён.');
                });
            }}>
                <TextField required type="number" size="small" label="Интервал, минут" value={orderSyncInterval}
                    onChange={event => setOrderSyncDraft(event.target.value)} slotProps={{ htmlInput: { min: 1, step: 1 } }} />
                <Button type="submit" variant="outlined"
                    disabled={busy || Number(orderSyncInterval) === workspace.orders_sync_interval}>Сохранить</Button>
            </Box>
        </Paper>
        <Paper className="panel" sx={{ p: 2.5 }}>
            <Typography variant="h6" component="h2">Номенклатура 1С</Typography>
            <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>
                Ежедневно в 07:00 по Москве · Товаров в каталоге {catalog.catalog_count.toLocaleString('ru-RU')} · Последняя загрузка {date(catalog.catalog_synced_at)}
            </Typography>
            <Box component="form" sx={{ display: 'flex', flexWrap: 'wrap', gap: 1.5 }} onSubmit={event => {
                event.preventDefault();
                run(async () => {
                    await api('catalog', 'PUT', { catalog_url: url.trim() });
                    await refresh();
                    flash('Адрес сохранён. Можно обновить каталог сейчас или дождаться утренней загрузки.');
                });
            }}>
                <TextField required type="url" size="small" label="URL каталога XML" value={url}
                    onChange={event => setUrl(event.target.value)} sx={{ flex: '1 1 350px' }} />
                <Button type="submit" disabled={busy || !changed} variant="outlined">Сохранить адрес</Button>
                <Button disabled={busy || changed} variant="contained" onClick={() => run(async () => {
                    try {
                        const result = await api('catalog/sync', 'POST');
                        flash('Каталог обновлён. Загружено товаров — ' + result.count);
                    } finally {
                        await refresh();
                    }
                })}>Обновить сейчас</Button>
            </Box>
            {catalog.catalog_error && <Typography color="error" sx={{ mt: 1 }}>{catalog.catalog_error}</Typography>}
        </Paper>
        <Paper className="panel">
            <div className="panel-header"><Typography variant="h6" component="h2">Кабинеты Ozon</Typography>
                <Button startIcon={<Add />} onClick={() => setModal({ account: {} })}>Добавить кабинет</Button></div>
            {workspace.accounts.length ? <TableContainer><Table><TableHead><TableRow>
                <TableCell>Площадка</TableCell><TableCell>Кабинет</TableCell><TableCell>Юрлицо</TableCell><TableCell>Client ID</TableCell><TableCell>API-ключ</TableCell><TableCell>Действия</TableCell>
            </TableRow></TableHead><TableBody>{workspace.accounts.map(account => <TableRow key={account.client_id}>
                <TableCell>Ozon</TableCell><TableCell>{account.name}<small className="blocked">{account.sync_error}</small></TableCell>
                <TableCell>{account.entity || '—'}</TableCell><TableCell>{account.client_id}</TableCell>
                <TableCell>{account.has_key ? 'Задан' : '—'}</TableCell><TableCell align="right">
                    <Button onClick={() => setModal({ account })}>Редактировать</Button>
                    <Button color="error" onClick={() => setModal({ remove: account })}>Удалить</Button>
                </TableCell></TableRow>)}</TableBody></Table></TableContainer>
                : <p className="empty">Добавьте кабинеты для загрузки отправлений.</p>}
        </Paper>
        <Paper className="panel">
            <div className="panel-header"><Typography variant="h6" component="h2">Честный ЗНАК</Typography>
                <Button startIcon={<Add />} onClick={() => setModal({ markingAccount: {} })}>Добавить организацию или ИП</Button></div>
            <Grid headers={['Организация или ИП', 'ИНН', 'API-ключ', 'Действия']}>
                {workspace.marking_accounts.map(account => <TableRow key={account.id}>
                    <TableCell>{account.name}</TableCell><TableCell>{account.inn}</TableCell>
                    <TableCell>
                        <Button disabled={busy} onClick={() => run(async () => {
                            const { api_key: key } = await api(`marking-accounts/${account.id}/key`);
                            setModal({ markingKey: { account, key } });
                        })}>Показать ключ</Button>
                    </TableCell><TableCell>
                        <Button onClick={() => setModal({ markingAccount: account })}>Редактировать</Button>
                        <Tooltip title="Проверить соединение">
                            <span>
                                <IconButton aria-label={`Проверить соединение с «Честным ЗНАКом» для ${account.name}`}
                                    disabled={busy} onClick={() => run(async () => {
                                        try {
                                            const result = await api(`marking-accounts/${account.id}/check-connection`, 'POST');
                                            setModal({ markingConnection: { account, ...result } });
                                        } catch (error) {
                                            const status = error.status ? ` (HTTP ${error.status})` : '';
                                            setModal({ markingConnection: { account, connected: false, log: [
                                                'Запрос проверки к WMS завершился ошибкой' + status + '.',
                                                error.message,
                                            ] } });
                                        }
                                    })}>
                                    <NetworkCheckOutlined fontSize="small" />
                                </IconButton>
                            </span>
                        </Tooltip>
                        <Button color="error" disabled={busy} onClick={() => setModal({ removeMarkingAccount: account })}>Удалить</Button>
                    </TableCell>
                </TableRow>)}
            </Grid>
            {!workspace.marking_accounts.length && <p className="empty">Добавьте организацию или ИП и укажите API-ключ.</p>}
        </Paper>
        <Paper className="panel">
            <div className="panel-header"><Typography variant="h6" component="h2">Кладовщики</Typography>
                <Button startIcon={<Add />} onClick={() => setModal({ worker: {} })}>Добавить кладовщика</Button></div>
            {workspace.workers.length ? <Grid headers={['Имя', 'Логин', 'Действия']}>
                {workspace.workers.map(worker => <TableRow key={worker.id}>
                    <TableCell>{worker.name}</TableCell><TableCell>{worker.email}</TableCell>
                    <TableCell>
                        <Button onClick={() => setModal({ worker })}>Редактировать</Button>
                        <Button color="error" onClick={() => setModal({ removeWorker: worker })}>Удалить</Button>
                    </TableCell>
                </TableRow>)}
            </Grid> : <p className="empty">Добавьте кладовщика для входа в ТСД.</p>}
        </Paper>
    </div>;
}

export function WorkspaceDialog({ context: { api, setModal, busy, run, refresh, flash, workspace, navigate }, modal, print }) {
    const close = () => setModal(null);
    function save(event, action, message = 'Изменения сохранены.') {
        event.preventDefault();
        const fields = Object.fromEntries(new FormData(event.currentTarget));
        run(async () => { await action(fields); await refresh(); close(); flash(message); });
    }

    const detail = workspace.lists.find(list => list.id === modal?.detail);
    const statusEdit = modal?.statusEdit;
    const orderList = workspace.lists.find(list => list.id === modal?.order?.list_id);
    const orderRow = orderList?.rows.find(row => row.id === modal.order.id);
    const dismiss = statusEdit ? () => setModal(statusEdit.back) : close;
    const editStatus = (listId, row) => setModal({ statusEdit: { listId, row, target: 'assigned', back: modal } });
    const draft = modal?.draft;
    const markingAccount = modal?.markingAccount;
    const markingConnection = modal?.markingConnection;
    const markingKey = modal?.markingKey;
    const removeMarkingAccount = modal?.removeMarkingAccount;
    const worker = modal?.worker;
    const removeWorker = modal?.removeWorker;
    return <Dialog open={Boolean(modal)} onClose={dismiss} fullWidth maxWidth={print || detail || draft ? 'lg' : modal?.order || markingConnection ? 'md' : 'sm'}>
        {statusEdit && <Box component="form" key={statusEdit.row.id} onSubmit={event => {
            event.preventDefault();
            const fields = Object.fromEntries(new FormData(event.currentTarget));
            run(async () => {
                await api('lists/' + statusEdit.listId + '/rows/' + statusEdit.row.id + '/status', 'PUT', {
                    ...fields, status: statusEdit.target, picking_revision: statusEdit.row.picking_revision,
                    current_status: statusEdit.row.status,
                });
                await refresh();
                setModal(statusEdit.back.detail ? statusEdit.back : null);
                flash(statusEdit.target === 'new' ? 'Отправление возвращено в очередь заказов.'
                    : statusEdit.target === 'assigned' ? 'Отправление ожидает сборки на этом листе.' : 'Статус изменён.');
            });
        }}>
            <DismissibleDialogTitle onClose={dismiss}>Статус отправления №{statusEdit.row.posting}</DismissibleDialogTitle>
            <DialogContent><div className="form">
                <Status value={statusEdit.row.status} />
                <TextField select label="Новый статус" value={statusEdit.target}
                    onChange={event => setModal({ statusEdit: { ...statusEdit, target: event.target.value } })}>
                    <MenuItem value="assigned">{statusEdit.row.status === 'withdrawn'
                        ? 'Ожидает сборки · вернуть на этот лист' : 'Ожидает сборки · начать заново на этом листе'}</MenuItem>
                    {statusEdit.row.status !== 'withdrawn' && <MenuItem value="new">Новый заказ · вернуть в очередь заказов</MenuItem>}
                    <MenuItem value="deferred">Отложено</MenuItem>
                    <MenuItem value="issue">Проблема на складе</MenuItem>
                </TextField>
                {statusEdit.target === 'issue' && <TextField select name="reason" label="Причина" defaultValue="Брак" required>
                    <MenuItem value="Брак">Брак</MenuItem>
                    <MenuItem value="Товар не найден">Товар не найден</MenuItem>
                </TextField>}
                <Typography variant="body2" color="text.secondary">После синхронизации ТСД сбросит старые сканы этой строки.</Typography>
            </div></DialogContent>
            <DialogActions>
                <Button type="submit" variant="contained" disabled={busy}>Сохранить</Button></DialogActions>
        </Box>}
        {modal?.removeList && <>
            <DismissibleDialogTitle onClose={dismiss}>Удалить сборочный лист №{modal.removeList}?</DismissibleDialogTitle>
            <DialogContent>Заказы, ожидающие сборки, и тестовые сборки вернутся в очередь.</DialogContent>
            <DialogActions><Button onClick={close}>Отмена</Button>
                <Button color="error" variant="contained" disabled={busy} onClick={() => run(async () => {
                    try {
                        await api('lists/' + modal.removeList, 'DELETE');
                        close();
                        flash('Сборочный лист удалён.');
                    } finally {
                        await refresh();
                    }
                })}>Удалить лист</Button>
            </DialogActions>
        </>}
        {markingConnection && <>
            <DismissibleDialogTitle onClose={dismiss}>
                {markingConnection.connected ? 'Соединение с «Честным ЗНАКом» установлено' : 'Не удалось проверить соединение'}
            </DismissibleDialogTitle>
            <DialogContent dividers>
                <Typography>{markingConnection.account.name} · ИНН {markingConnection.account.inn}</Typography>
                {markingConnection.log?.length > 0 && <Alert severity="error" sx={{ mt: 2, whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>
                    {markingConnection.log.join('\n')}
                </Alert>}
                {[
                    ['Запрос к «Честному ЗНАКу»', markingConnection.request],
                    ['Ответ «Честного ЗНАКа»', markingConnection.response],
                ].filter(([, value]) => value).map(([label, value]) => <Box key={label} sx={{ mt: 2 }}>
                    <Typography component="h3" variant="subtitle2">{label}</Typography>
                    <Box component="pre" sx={{ m: 0, p: 1.5, bgcolor: 'action.hover', whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>
                        {value}
                    </Box>
                </Box>)}
            </DialogContent>
            <DialogActions><Button onClick={dismiss}>Закрыть</Button></DialogActions>
        </>}
        {markingKey && <>
            <DismissibleDialogTitle onClose={dismiss}>API-ключ «Честного ЗНАКа»</DismissibleDialogTitle>
            <DialogContent dividers>
                <Typography>{markingKey.account.name} · ИНН {markingKey.account.inn}</Typography>
                <TextField fullWidth multiline maxRows={8} label="API-ключ" value={markingKey.key} sx={{ mt: 2 }}
                    slotProps={{ input: { readOnly: true, sx: { fontFamily: 'monospace' } } }} />
            </DialogContent>
            <DialogActions>
                <Button onClick={dismiss}>Закрыть</Button>
                <Button variant="contained" disabled={busy} onClick={() => run(async () => {
                    try {
                        await navigator.clipboard.writeText(markingKey.key);
                    } catch {
                        throw new Error('Буфер обмена недоступен. Выделите API-ключ и скопируйте вручную.');
                    }
                    flash('API-ключ скопирован.');
                })}>Скопировать ключ</Button>
            </DialogActions>
        </>}
        {removeMarkingAccount && <>
            <DismissibleDialogTitle onClose={dismiss}>Удалить учётную запись «Честного ЗНАКа»?</DismissibleDialogTitle>
            <DialogContent>
                <Typography>{removeMarkingAccount.name} · ИНН {removeMarkingAccount.inn}</Typography>
            </DialogContent>
            <DialogActions>
                <Button onClick={dismiss}>Отмена</Button>
                <Button color="error" variant="contained" disabled={busy} onClick={() => run(async () => {
                    await api(`marking-accounts/${removeMarkingAccount.id}`, 'DELETE');
                    close();
                    await refresh();
                    flash('Учётная запись «Честного ЗНАКа» удалена.');
                })}>Удалить</Button>
            </DialogActions>
        </>}
        {markingAccount && <Box component="form" onSubmit={event => save(event, fields => markingAccount.id
            ? api('marking-accounts/' + markingAccount.id, 'PUT', fields) : api('marking-accounts', 'POST', fields))}>
            <DismissibleDialogTitle onClose={dismiss}>{markingAccount.id ? 'Редактировать учётную запись' : 'Добавить организацию или ИП'}</DismissibleDialogTitle>
            <DialogContent><div className="form">
                <TextField required name="name" label="Организация или ИП" defaultValue={markingAccount.name} />
                <TextField required name="inn" label="ИНН" defaultValue={markingAccount.inn}
                    helperText="10 цифр для организации или 12 цифр для ИП"
                    slotProps={{ htmlInput: { inputMode: 'numeric', pattern: '(?:[0-9]{10}|[0-9]{12})' } }} />
                <TextField required={!markingAccount.id} name="api_key" type="password" autoComplete="new-password"
                    label={markingAccount.id ? 'Новый API-ключ' : 'API-ключ'}
                    helperText={markingAccount.id ? 'Оставьте поле пустым, чтобы сохранить ключ для текущего ИНН.' : ''} />
            </div></DialogContent>
            <DialogActions>
                <Button type="submit" variant="contained" disabled={busy}>Сохранить</Button></DialogActions>
        </Box>}
        {draft && <>
            <DismissibleDialogTitle onClose={dismiss}>Сборочный лист · черновик</DismissibleDialogTitle>
            <DialogContent>
                <p>Дата сборки {pickDate(draft)} · заказов {draft.rows.length} · {deliveryLabel(draft.delivery)}</p>
                <Grid headers={['Отправление', 'Изображение', 'Артикул маркетплейса', 'Артикул и название 1С', 'Площадка и кабинет', 'Срок отгрузки', 'Статус']}>
                    {draft.rows.map(row => itemCells(row, true))}
                </Grid>
            </DialogContent>
            <DialogActions>
                <Button disabled={busy} variant="contained" onClick={() => run(async () => {
                    const result = await api('lists', 'POST', { ids: draft.rows.map(r => r.id), delivery: draft.delivery, pick_date: draft.pick_date });
                    await refresh();
                    navigate('lists');
                    setModal({ detail: result.number });
                    flash('Выпущен лист №' + result.number);
                })}>Выпустить лист</Button></DialogActions>
        </>}
        {detail && <>
            <DismissibleDialogTitle onClose={dismiss}>Лист №{detail.id} · версия 1</DismissibleDialogTitle>
            <DialogContent>
                <p>{deliveryLabel(detail.delivery)} · {pickDate(detail)}</p>
                <Grid headers={['Отправление', 'Товар', 'Статус', 'Причина', 'Действия']}>
                    {detail.rows.map(row => <TableRow key={row.id}>
                        <TableCell>{row.posting}</TableCell>
                        <TableCell>{row.products.map(p => (p.oneName || p.name) + ' × ' + p.quantity).join(', ')}</TableCell>
                        <TableCell><Status value={row.status} /></TableCell><TableCell>{row.issue || '—'}</TableCell>
                        <TableCell>{row.can_edit_status && <Button onClick={() => editStatus(detail.id, row)}>Изменить статус</Button>}</TableCell>
                    </TableRow>)}
                </Grid>
            </DialogContent>
            <DialogActions>
                {detail.can_delete && <Button color="error" onClick={() => setModal({ removeList: detail.id })}>Удалить</Button>}
                <Button variant="contained" onClick={() => setModal({ listId: detail.id })}>Печатная форма</Button></DialogActions>
        </>}
        {modal?.repeat && <>
            <DismissibleDialogTitle onClose={dismiss}>Добавить ранее выданные · {modal.repeat}</DismissibleDialogTitle>
            <DialogContent>
                <p>В очередь можно вернуть отложенные отправления, заказы с проблемами и тестовые сборки.</p>
                {workspace.orders.filter(r => r.delivery === modal.repeat && ['simulated', 'deferred', 'issue'].includes(r.status)).map(order =>
                    <Button key={order.id} onClick={() => setModal({ order })}>№{order.posting} · {order.account}</Button>)}
            </DialogContent>
        </>}
        {modal?.remove && <>
            <DismissibleDialogTitle onClose={dismiss}>Удалить кабинет «{modal.remove.name}»?</DismissibleDialogTitle>
            <DialogContent>Ключ будет удалён, обмен с Ozon прекратится. История заказов и листов сохранится.</DialogContent>
            <DialogActions><Button onClick={close}>Отмена</Button>
                <Button color="error" variant="contained" disabled={busy} onClick={() => run(async () => {
                    await api('accounts/' + modal.remove.id, 'DELETE');
                    await refresh();
                    close();
                    flash('Кабинет удалён.');
                })}>Удалить</Button></DialogActions>
        </>}
        {print && <>
            <DismissibleDialogTitle onClose={dismiss}>Печать сборочного листа</DismissibleDialogTitle><DialogContent>{print}</DialogContent>
            <DialogActions><Button startIcon={<PrintOutlined />} variant="contained" onClick={() => window.print()}>Печать</Button></DialogActions>
        </>}
        {modal?.disableTest && <>
            <DismissibleDialogTitle onClose={dismiss}>Выключить тестовый режим?</DismissibleDialogTitle>
            <DialogContent>Новые операции будут выполняться в рабочем режиме. Запросы из журнала останутся в файле.</DialogContent>
            <DialogActions><Button onClick={close}>Оставить включённым</Button>
                <Button variant="contained" disabled={busy} onClick={() => run(async () => {
                    await api('settings', 'PUT', { test_mode: false }); await refresh(); close(); flash('Тестовый режим выключен.');
                })}>Выключить</Button></DialogActions>
        </>}
        {modal?.account && <Box component="form" onSubmit={event => save(event, fields => modal.account.id ? api('accounts/' + modal.account.id, 'PUT', fields) : api('accounts', 'POST', fields))}>
            <DismissibleDialogTitle onClose={dismiss}>{modal.account.id ? 'Редактировать кабинет Ozon' : 'Добавить кабинет Ozon'}</DismissibleDialogTitle>
            <DialogContent><div className="form">
                <TextField required name="name" label="Название кабинета" defaultValue={modal.account.name} />
                <TextField required name="client_id" label="Client ID" defaultValue={modal.account.client_id} slotProps={{ input: { readOnly: modal.account.client_id === 'demo' } }} />
                <TextField name="entity" label="Юридическое лицо" defaultValue={modal.account.entity || ''} />
                <TextField select name="marking_inn" label="Организация для запросов в «Честный ЗНАК»"
                    defaultValue={modal.account.marking_inn || ''}>
                    <MenuItem value="">Автоматически</MenuItem>
                    {workspace.marking_accounts.map(account =>
                        <MenuItem key={account.inn} value={account.inn}>{account.name} · {account.inn}</MenuItem>)}
                </TextField>
                    {modal.account.client_id !== 'demo' && <TextField required={!modal.account.id} name="api_key" type="password"
                        label={modal.account.id ? 'Новый API-ключ' : 'API-ключ'} autoComplete="new-password"
                        helperText={modal.account.id ? 'Оставьте поле пустым, чтобы сохранить текущий ключ.' : ''} />}
            </div></DialogContent>
            <DialogActions><Button disabled={busy} type="submit" variant="contained">Сохранить</Button></DialogActions>
        </Box>}
        {worker && <Box component="form" key={worker.id ?? 'new-worker'} onSubmit={event => save(event, fields =>
            worker.id ? api('workers/' + worker.id, 'PUT', fields) : api('workers', 'POST', fields)
        )}>
            <DismissibleDialogTitle onClose={dismiss}>{worker.id ? 'Редактировать кладовщика' : 'Добавить кладовщика'}</DismissibleDialogTitle>
            <DialogContent><div className="form">
                <TextField required name="name" label="Имя" defaultValue={worker.name ?? ''} slotProps={{ htmlInput: { maxLength: 100 } }} />
                <TextField required name="email" type="email" label="Логин" defaultValue={worker.email ?? ''} slotProps={{ htmlInput: { maxLength: 254 } }} />
                <TextField required={!worker.id} name="password" type="password" label={worker.id ? 'Новый пароль' : 'Пароль'}
                    autoComplete="new-password" slotProps={{ htmlInput: { minLength: 8, maxLength: 72 } }}
                    helperText={worker.id ? 'Оставьте поле пустым, чтобы сохранить пароль. После смены логина или пароля войдите в ТСД заново.' : ''} />
            </div></DialogContent>
            <DialogActions><Button disabled={busy} type="submit" variant="contained">Сохранить</Button></DialogActions>
        </Box>}
        {removeWorker && <>
            <DismissibleDialogTitle onClose={dismiss}>Удалить кладовщика «{removeWorker.name}»?</DismissibleDialogTitle>
            <DialogContent>Доступ к ТСД по логину {removeWorker.email} будет закрыт. История сборки сохранится.</DialogContent>
            <DialogActions><Button onClick={close}>Отмена</Button>
                <Button color="error" variant="contained" disabled={busy} onClick={() => run(async () => {
                    await api('workers/' + removeWorker.id, 'DELETE');
                    await refresh();
                    close();
                    flash('Кладовщик удалён.');
                })}>Удалить</Button>
            </DialogActions>
        </>}
        {modal?.order && <Box component="form" onSubmit={event => save(event, fields => {
                const products = {};
                const codes = {};
                for (const [name, value] of Object.entries(fields)) {
                    const [id, key] = name.split('.');
                    if (key === 'barcode') codes[id] = value;
                    else (products[id] ??= {})[key] = value;
                }
                return api('shipments/' + modal.order.id + '/barcodes', 'PUT', { codes, products });
            })}>
            <DismissibleDialogTitle onClose={dismiss}>Отправление №{modal.order.posting}</DismissibleDialogTitle>
            <DialogContent><Status value={modal.order.status} />
                {modal.order.issue && <p>{modal.order.issue}</p>}
                <p>Ozon · {modal.order.account} · {modal.order.entity || 'Юрлицо не задано'} · {modal.order.delivery}</p>
                {modal.order.products.map(product => <div key={product.id}>
                    <h3>{product.name} × {product.quantity}</h3>
                    <Photo product={product} />
                    <div className="product-fields">
                        {Object.entries({ article: 'Артикул маркетплейса', oneArticle: 'Артикул 1С', oneName: 'Название 1С',
                            barcode: 'Товарный штрихкод', category: 'Категория', variant: 'Вариант или цвет', photo: 'Изображение (HTTPS)' })
                            .filter(([key]) => key !== 'photo' || product.photo !== '/bicycle.svg')
                            .map(([key, label]) => <TextField key={key} name={product.id + '.' + key} label={label}
                                defaultValue={product[key] || ''} size="small" slotProps={{ input: { readOnly: modal.order.status !== 'new' } }} />)}
                    </div>
                </div>)}
            </DialogContent>
            {(orderRow?.can_edit_status || ['new', 'simulated', 'deferred', 'issue'].includes(modal.order.status)) && <DialogActions>
                {modal.order.status === 'new' && <Button disabled={busy} type="submit" variant="contained">Сохранить</Button>}
                {orderRow?.can_edit_status && <Button disabled={busy} onClick={() => editStatus(orderList.id, orderRow)}>Изменить статус</Button>}
                {['simulated', 'deferred', 'issue'].includes(modal.order.status) && !orderRow && <Button disabled={busy} onClick={() => run(async () => {
                    await api('shipments/' + modal.order.id + '/reopen', 'POST'); await refresh(); close(); flash('Отправление возвращено в очередь.');
                })}>Вернуть в очередь</Button>}
            </DialogActions>}
        </Box>}
    </Dialog>;
}
