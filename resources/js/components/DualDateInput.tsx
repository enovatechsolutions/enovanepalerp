import { useEffect, useMemo, useRef, useState } from 'react';
import { Calendar, ChevronLeft, ChevronRight } from 'lucide-react';
import {
    adToBs,
    BS_MONTH_NAMES,
    BS_YEARS,
    bsMonthCalendar,
    bsToAd,
    formatBsDate,
    parseBsDate,
} from '../lib/bikramSambat';

export interface DualDateInputProps {
    value: string;
    onChange: (adDate: string) => void;
    required?: boolean;
    disabled?: boolean;
    size?: 'default' | 'sm';
    defaultMode?: 'bs' | 'ad';
    ariaLabel?: string;
    className?: string;
}

const WEEKDAYS = ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'] as const;

function getLocalTodayAd(): string {
    const now = new Date();
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
}

export function DualDateInput({
    value,
    onChange,
    required = false,
    disabled = false,
    size = 'default',
    defaultMode = 'bs',
    ariaLabel = 'Date',
    className = '',
}: DualDateInputProps) {
    const [mode, setMode] = useState<'bs' | 'ad'>(defaultMode);
    const bsInfo = useMemo(() => (value ? adToBs(value) : null), [value]);

    const [bsDraft, setBsDraft] = useState<string>(() => bsInfo?.formatted ?? '');
    const [bsInvalid, setBsInvalid] = useState(false);
    const [popoverOpen, setPopoverOpen] = useState(false);
    const [alignRight, setAlignRight] = useState(false);

    const todayAd = useMemo(() => getLocalTodayAd(), []);
    const todayBs = useMemo(() => adToBs(todayAd), [todayAd]);

    const fallbackYear = bsInfo?.year ?? todayBs?.year ?? BS_YEARS[0];
    const fallbackMonth = bsInfo?.month ?? todayBs?.month ?? 1;
    const [viewYear, setViewYear] = useState<number>(fallbackYear);
    const [viewMonth, setViewMonth] = useState<number>(fallbackMonth);

    const rootRef = useRef<HTMLDivElement>(null);
    const bsInputRef = useRef<HTMLInputElement>(null);
    const invalidHint = `No such BS date. Use YYYY-MM-DD (${BS_YEARS[0]}–${BS_YEARS[BS_YEARS.length - 1]})`;

    useEffect(() => {
        bsInputRef.current?.setCustomValidity(bsInvalid ? invalidHint : '');
    }, [bsInvalid, invalidHint, mode]);

    useEffect(() => {
        setBsDraft((draft) => {
            const typed = parseBsDate(draft);
            // "2083-09-1" is a date already, but the user may still be typing "2083-09-17".
            const isSameDate = typed && bsInfo && formatBsDate(typed.year, typed.month, typed.day) === bsInfo.formatted;
            return isSameDate ? draft : (bsInfo?.formatted ?? '');
        });
        setBsInvalid(false);
        if (bsInfo) {
            setViewYear(bsInfo.year);
            setViewMonth(bsInfo.month);
        }
    }, [bsInfo]);

    useEffect(() => {
        if (!popoverOpen) return;

        const handlePointerDown = (e: PointerEvent) => {
            if (rootRef.current && !rootRef.current.contains(e.target as Node)) {
                setPopoverOpen(false);
            }
        };
        const handleKeyDown = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                setPopoverOpen(false);
            }
        };

        document.addEventListener('pointerdown', handlePointerDown);
        document.addEventListener('keydown', handleKeyDown);
        return () => {
            document.removeEventListener('pointerdown', handlePointerDown);
            document.removeEventListener('keydown', handleKeyDown);
        };
    }, [popoverOpen]);

    const openPopover = () => {
        if (disabled) return;
        if (!popoverOpen && rootRef.current) {
            const rect = rootRef.current.getBoundingClientRect();
            const popoverWidth = 280;
            setAlignRight(rect.left + popoverWidth > window.innerWidth - 12);
            const targetBs = bsInfo ?? todayBs;
            if (targetBs) {
                setViewYear(targetBs.year);
                setViewMonth(targetBs.month);
            }
        }
        setPopoverOpen((prev) => !prev);
    };

    const handleBsTextChange = (raw: string) => {
        setBsDraft(raw);
        const trimmed = raw.trim();
        if (!trimmed) {
            setBsInvalid(false);
            if (!required) onChange('');
            return;
        }
        const parsed = parseBsDate(trimmed);
        if (parsed) {
            const convertedAd = bsToAd(parsed.year, parsed.month, parsed.day);
            if (convertedAd) {
                setBsInvalid(false);
                setViewYear(parsed.year);
                setViewMonth(parsed.month);
                onChange(convertedAd);
                return;
            }
        }
        setBsInvalid(trimmed.length >= 8);
    };

    const handleBsTextBlur = () => {
        if (!bsDraft.trim() && !required) {
            setBsInvalid(false);
            return;
        }
        const parsed = parseBsDate(bsDraft);
        if (!parsed) {
            if (bsInvalid) return;
            setBsDraft(bsInfo?.formatted ?? '');
            setBsInvalid(false);
        } else {
            setBsDraft(formatBsDate(parsed.year, parsed.month, parsed.day));
            setBsInvalid(false);
        }
    };

    const handleAdChange = (nextAd: string) => {
        onChange(nextAd);
    };

    const selectBsDay = (day: number) => {
        const convertedAd = bsToAd(viewYear, viewMonth, day);
        if (!convertedAd) return;
        setBsDraft(formatBsDate(viewYear, viewMonth, day));
        setBsInvalid(false);
        onChange(convertedAd);
        setPopoverOpen(false);
    };

    const shiftMonth = (delta: -1 | 1) => {
        let nextMonth = viewMonth + delta;
        let nextYear = viewYear;
        if (nextMonth < 1) {
            nextMonth = 12;
            nextYear -= 1;
        } else if (nextMonth > 12) {
            nextMonth = 1;
            nextYear += 1;
        }
        if (!BS_YEARS.includes(nextYear)) return;
        setViewYear(nextYear);
        setViewMonth(nextMonth);
    };

    const selectToday = () => {
        onChange(todayAd);
        if (todayBs) {
            setViewYear(todayBs.year);
            setViewMonth(todayBs.month);
            setBsDraft(todayBs.formatted);
        }
        setBsInvalid(false);
        setPopoverOpen(false);
    };

    const calendar = useMemo(() => bsMonthCalendar(viewYear, viewMonth), [viewYear, viewMonth]);
    const minYear = BS_YEARS[0];
    const maxYear = BS_YEARS[BS_YEARS.length - 1];
    const canGoPrev = !(viewYear === minYear && viewMonth === 1);
    const canGoNext = !(viewYear === maxYear && viewMonth === 12);

    const renderBsInput = (isPrimary: boolean) => (
        <div className={`dual-date__bs-wrap ${bsInvalid ? 'is-invalid' : ''}`}>
            <input
                ref={bsInputRef}
                type="text"
                inputMode="numeric"
                value={bsDraft}
                required={required && isPrimary}
                disabled={disabled}
                placeholder="YYYY-MM-DD"
                aria-label={`${ariaLabel} (Nepali BS)`}
                title={bsInfo ? bsInfo.label : 'Nepali BS date (YYYY-MM-DD)'}
                onChange={(e) => handleBsTextChange(e.target.value)}
                onBlur={handleBsTextBlur}
                className="dual-date__field font-mono"
            />
            <button
                type="button"
                disabled={disabled}
                onClick={openPopover}
                aria-label="Open Nepali calendar picker"
                aria-expanded={popoverOpen}
                className="dual-date__cal-btn"
                title="Pick Nepali (BS) date"
            >
                <Calendar className="w-3.5 h-3.5" />
            </button>
        </div>
    );

    const renderAdInput = (isPrimary: boolean) => (
        <input
            type="date"
            value={value}
            required={required && isPrimary}
            disabled={disabled}
            aria-label={`${ariaLabel} (English AD)`}
            title="English (AD) date"
            onChange={(e) => handleAdChange(e.target.value)}
            className="dual-date__field dual-date__ad-field font-mono"
        />
    );

    return (
        <div
            ref={rootRef}
            className={`dual-date ${size === 'sm' ? 'dual-date--sm' : ''} ${className}`.trim()}
        >
            <div className="dual-date__primary">
                <div className="dual-date__toggle" role="group" aria-label={`${ariaLabel} calendar mode`}>
                    <button
                        type="button"
                        disabled={disabled}
                        aria-pressed={mode === 'bs'}
                        onClick={() => setMode('bs')}
                        title="Enter or pick Nepali (Bikram Sambat) date first"
                    >
                        BS
                    </button>
                    <button
                        type="button"
                        disabled={disabled}
                        aria-pressed={mode === 'ad'}
                        onClick={() => setMode('ad')}
                        title="Enter or pick English (Gregorian AD) date first"
                    >
                        AD
                    </button>
                </div>
                <div className="dual-date__control">
                    {mode === 'bs' ? renderBsInput(true) : renderAdInput(true)}
                </div>
            </div>

            <div className="dual-date__secondary">
                <span className="dual-date__tag">{mode === 'bs' ? 'AD' : 'BS'}</span>
                <div className="dual-date__control">
                    {mode === 'bs' ? renderAdInput(false) : renderBsInput(false)}
                </div>
            </div>

            {bsInvalid && (
                <div className="dual-date__hint" role="status">
                    {invalidHint}
                </div>
            )}

            {popoverOpen && calendar && (
                <div
                    className={`dual-date__popover ${alignRight ? 'dual-date__popover--right' : ''}`}
                    role="dialog"
                    aria-label="Nepali BS Calendar"
                >
                    <div className="dual-date__pop-head">
                        <button
                            type="button"
                            disabled={!canGoPrev}
                            onClick={() => shiftMonth(-1)}
                            aria-label="Previous BS month"
                            className="dual-date__nav-btn"
                        >
                            <ChevronLeft className="w-4 h-4" />
                        </button>
                        <div className="dual-date__pop-selects">
                            <select
                                value={viewMonth}
                                onChange={(e) => setViewMonth(Number(e.target.value))}
                                aria-label="Nepali BS month"
                                className="dual-date__pop-select"
                            >
                                {BS_MONTH_NAMES.map((name, idx) => (
                                    <option key={name} value={idx + 1}>
                                        {name}
                                    </option>
                                ))}
                            </select>
                            <select
                                value={viewYear}
                                onChange={(e) => setViewYear(Number(e.target.value))}
                                aria-label="Nepali BS year"
                                className="dual-date__pop-select font-mono"
                            >
                                {BS_YEARS.map((yr) => (
                                    <option key={yr} value={yr}>
                                        {yr}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <button
                            type="button"
                            disabled={!canGoNext}
                            onClick={() => shiftMonth(1)}
                            aria-label="Next BS month"
                            className="dual-date__nav-btn"
                        >
                            <ChevronRight className="w-4 h-4" />
                        </button>
                    </div>

                    <div className="dual-date__weekdays">
                        {WEEKDAYS.map((wd) => (
                            <span key={wd}>{wd}</span>
                        ))}
                    </div>

                    <div className="dual-date__days">
                        {Array.from({ length: calendar.firstWeekday }).map((_, i) => (
                            <span key={`empty-${i}`} className="dual-date__empty" />
                        ))}
                        {Array.from({ length: calendar.daysInMonth }).map((_, idx) => {
                            const day = idx + 1;
                            const isSelected =
                                bsInfo?.year === viewYear &&
                                bsInfo?.month === viewMonth &&
                                bsInfo?.day === day;
                            const isToday =
                                todayBs?.year === viewYear &&
                                todayBs?.month === viewMonth &&
                                todayBs?.day === day;
                            return (
                                <button
                                    key={day}
                                    type="button"
                                    onClick={() => selectBsDay(day)}
                                    className={`dual-date__day ${isSelected ? 'is-selected' : ''} ${
                                        isToday ? 'is-today' : ''
                                    }`.trim()}
                                >
                                    {day}
                                </button>
                            );
                        })}
                    </div>

                    <div className="dual-date__pop-foot">
                        <button type="button" onClick={selectToday} className="dual-date__today-btn">
                            Today{todayBs ? ` (${todayBs.formatted})` : ''}
                        </button>
                        <span className="dual-date__ad-preview font-mono">
                            {value ? `AD ${value}` : 'AD —'}
                        </span>
                    </div>
                </div>
            )}
        </div>
    );
}
