import React, { useEffect, useState } from 'react';
import { Alert, Box, Button, Chip, LinearProgress, Paper, Tab, Tabs, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Typography } from '@mui/material';

const time = new Intl.DateTimeFormat('ru', {
    dateStyle: 'short', timeStyle: 'medium', timeZone: 'Europe/Moscow',
});
const outcomes = {
    done: ['Выполнено', 'success'],
    partial: ['Есть ошибки', 'warning'],
    sent: ['Отправлено', 'success'],
    simulated: ['Симуляция', 'info'],
    failed: ['Ошибка ответа', 'error'],
    unconfirmed: ['Ответ не получен', 'warning'],
};
const roles = { manager: 'Менеджер', worker: 'Кладовщик' };
const formatTime = timestamp => {
    const date = new Date(timestamp);
    return Number.isNaN(date.getTime()) ? '—' : time.format(date);
};

function Details({ entry }) {
    return <>
        {Object.entries(entry.details ?? {}).map(([label, value]) => <div key={label}>{label} · {value}</div>)}
        {(entry.request || entry.operation_id) && <details>
            <summary>{entry.request ? 'Данные запроса' : 'Идентификатор операции'}</summary>
            {entry.operation_id && <Typography variant="caption" component="div" sx={{ overflowWrap: 'anywhere' }}>
                {entry.operation_id}
            </Typography>}
            {entry.request?.body && <Box component="pre" sx={{
                m: 0, mt: 1, p: 1, bgcolor: 'background.default', maxWidth: 420, maxHeight: 260,
                overflow: 'auto', whiteSpace: 'pre-wrap', overflowWrap: 'anywhere',
            }}>{JSON.stringify(entry.request.body, null, 2)}</Box>}
        </details>}
    </>;
}

export function Journal({ api }) {
    const [source, setSource] = useState('activity');
    const [pages, setPages] = useState([null]);
    const [revision, setRevision] = useState(0);
    const [result, setResult] = useState(null);
    const [error, setError] = useState('');
    const cursor = pages.at(-1);

    useEffect(() => {
        let active = true;
        const query = new URLSearchParams({ source });
        if (cursor !== null) query.set('cursor', cursor);
        api('journal?' + query).then(data => {
            if (active) setResult(data);
        }).catch(error => {
            if (active) setError(error.message);
        });
        return () => { active = false; };
    }, [api, source, cursor, revision]);

    function load(nextPages) {
        setResult(null);
        setError('');
        setPages(nextPages);
        setRevision(value => value + 1);
    }

    return <Paper className="panel">
        <Box sx={{ display: 'flex', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', px: 2, gap: 1 }}>
            <Tabs value={source} variant="scrollable" aria-label="Записи журнала" onChange={(_, value) => {
                setSource(value);
                load([null]);
            }}>
                <Tab label="Действия и обмен" value="activity" />
                <Tab label="События сборки" value="picking" />
                <Tab label="Тестовые запросы" value="test" />
            </Tabs>
            <Button onClick={() => load([null])}>Обновить</Button>
        </Box>
        {!result && !error && <LinearProgress aria-label="Загрузка записей" />}
        {error && <Alert severity="error">{error}</Alert>}
        {result && (result.entries.length ? <TableContainer>
            <Table size="small" className="warehouse-grid" aria-label="Журнал действий">
                <TableHead><TableRow>
                    {['Время (МСК)', 'Кто', 'Действие', 'Куда', 'Результат', 'Детали'].map(label => <TableCell key={label}>{label}</TableCell>)}
                </TableRow></TableHead>
                <TableBody>{result.entries.map((entry, index) => {
                    const outcome = outcomes[entry.outcome];
                    return <TableRow key={index}>
                        <TableCell sx={{ whiteSpace: 'nowrap' }}>{formatTime(entry.timestamp)}</TableCell>
                        <TableCell>{entry.actor || '—'}{roles[entry.actor_role] && <small>{roles[entry.actor_role]}</small>}</TableCell>
                        <TableCell>{entry.description}</TableCell>
                        <TableCell>
                            {entry.account || (entry.request ? null : '—')}
                            {entry.request && <Typography variant="caption" component="div" sx={{ overflowWrap: 'anywhere', minWidth: 140 }}>
                                {entry.request.method} {entry.request.url}
                            </Typography>}
                        </TableCell>
                        <TableCell>{outcome ? <Chip size="small" label={outcome[0]} color={outcome[1]} /> : '—'}
                            {entry.http_status && <small>HTTP {entry.http_status}</small>}
                        </TableCell>
                        <TableCell><Details entry={entry} /></TableCell>
                    </TableRow>;
                })}</TableBody>
            </Table>
        </TableContainer> : <p className="empty">В этом журнале пока нет записей.</p>)}
        {(pages.length > 1 || result?.next != null) && <Box sx={{ display: 'flex', justifyContent: 'flex-end', gap: 1, p: 2 }}>
            <Button disabled={pages.length <= 1} onClick={() => load(pages.slice(0, -1))}>Новее</Button>
            <Button disabled={result?.next == null} onClick={() => load([...pages, result.next])}>Старее</Button>
        </Box>}
    </Paper>;
}
