import { BellSlot, DaySchedule, LessonItem } from "../types";

export interface CompareGroupSource {
  name: string;
  isPrimary: boolean;
  days: DaySchedule[];
}

export interface CompareSlotEntry {
  groupName: string;
  isPrimary: boolean;
  lessons: LessonItem[];
}

export interface ComparePairSlot {
  pairNumber: number;
  timeRange: string;
  allFree: boolean;
  entries: CompareSlotEntry[];
}

export interface GroupFinishInfo {
  name: string;
  isPrimary: boolean;
  pairCount: number;
  startTime: string | null;
  endTime: string | null;
}

export interface DayComparisonResult {
  slots: ComparePairSlot[];
  commonFreePairs: number[];
  allFreeAfter: string | null;
  groupFinishes: GroupFinishInfo[];
}

export function mergeCompareDates(sources: CompareGroupSource[]): { date: string; weekday: string }[] {
  const byDate = new Map<string, string>();
  for (const src of sources) {
    for (const d of src.days) {
      if (d.date && !byDate.has(d.date)) {
        byDate.set(d.date, d.weekday);
      }
    }
  }
  return Array.from(byDate.entries())
    .map(([date, weekday]) => ({ date, weekday }))
    .sort((a, b) => {
      const da = parseDateRu(a.date)?.getTime() ?? 0;
      const db = parseDateRu(b.date)?.getTime() ?? 0;
      return da - db;
    });
}

export function computeDayComparison(
  date: string,
  sources: CompareGroupSource[],
  bellsMonday: BellSlot[],
  bellsRegular: BellSlot[]
): DayComparisonResult {
  const parsedDate = parseDateRu(date);
  const isMon = parsedDate ? parsedDate.getDay() === 1 : false;
  const bells = isMon ? bellsMonday : bellsRegular;
  const bellTimeByPair = new Map<number, { start: string; end: string }>();
  for (const b of bells) {
    const s = (b.part1.split(/[–-]/)[0] || "").trim();
    const e = (b.part2.split(/[–-]/)[1] || "").trim();
    if (s && e) bellTimeByPair.set(b.pairNumber, { start: s, end: e });
  }

  let minPair = 99;
  let maxPair = 0;
  const dayByGroup = new Map<string, LessonItem[]>();

  const groupFinishes: GroupFinishInfo[] = sources.map((src) => {
    const day = src.days.find((d) => d.date === date);
    const lessons = day?.lessons ?? [];
    dayByGroup.set(src.name, lessons);

    let startMin: number | null = null;
    let startStr: string | null = null;
    let endMin: number | null = null;
    let endStr: string | null = null;

    for (const l of lessons) {
      if (l.pairNumber > 0) {
        if (l.pairNumber < minPair) minPair = l.pairNumber;
        if (l.pairNumber > maxPair) maxPair = l.pairNumber;
      }
      const fallback = bellTimeByPair.get(l.pairNumber);
      const sText = l.timeStart || fallback?.start || "";
      const eText = l.timeEnd || fallback?.end || "";
      const sm = parseMinutesStrict(sText);
      const em = parseMinutesStrict(eText);
      if (sm !== null && (startMin === null || sm < startMin)) {
        startMin = sm;
        startStr = sText;
      }
      if (em !== null && (endMin === null || em > endMin)) {
        endMin = em;
        endStr = eText;
      }
    }

    return {
      name: src.name,
      isPrimary: src.isPrimary,
      pairCount: lessons.length,
      startTime: startStr,
      endTime: endStr,
    };
  });

  if (maxPair === 0 || minPair === 99) {
    return {
      slots: [],
      commonFreePairs: [],
      allFreeAfter: null,
      groupFinishes,
    };
  }

  const slots: ComparePairSlot[] = [];
  const commonFreePairs: number[] = [];

  for (let p = minPair; p <= maxPair; p++) {
    const entries: CompareSlotEntry[] = sources.map((src) => ({
      groupName: src.name,
      isPrimary: src.isPrimary,
      lessons: (dayByGroup.get(src.name) ?? []).filter((l) => l.pairNumber === p),
    }));
    const allFree = entries.every((e) => e.lessons.length === 0);
    if (allFree) {
      commonFreePairs.push(p);
    }
    const firstWithTime = entries.flatMap((e) => e.lessons).find((l) => l.timeStart && l.timeEnd);
    const fallback = bellTimeByPair.get(p);
    const timeRange = firstWithTime
      ? `${firstWithTime.timeStart}–${firstWithTime.timeEnd}`
      : fallback
      ? `${fallback.start}–${fallback.end}`
      : "";

    slots.push({ pairNumber: p, timeRange, allFree, entries });
  }

  let latestEndMin = -1;
  let allFreeAfter: string | null = null;
  for (const gf of groupFinishes) {
    if (gf.endTime) {
      const m = parseMinutesStrict(gf.endTime);
      if (m !== null && m > latestEndMin) {
        latestEndMin = m;
        allFreeAfter = gf.endTime;
      }
    }
  }

  return { slots, commonFreePairs, allFreeAfter, groupFinishes };
}

export interface BellStatus {
  text: string;
  active: boolean;
  activePairNumber: number | null;
  nextPairNumber: number | null;
  currentSubject: string | null;
  currentRoom: string | null;
  nextSubject: string | null;
  nextRoom: string | null;
  subText: string | null;
  progressPercent: number | null;
}

export function getEkbNow(baseNow = new Date()): Date {
  // Екатеринбург круглогодично находится в UTC+5 без перехода на летнее время
  return new Date(baseNow.getTime() + (baseNow.getTimezoneOffset() + 300) * 60_000);
}

export function shortWeekday(weekday: string): string {
  const key = String(weekday || "").trim().toLowerCase();
  if (key.startsWith("пон")) return "Пн";
  if (key.startsWith("вто")) return "Вт";
  if (key.startsWith("сре")) return "Ср";
  if (key.startsWith("чет")) return "Чт";
  if (key.startsWith("пят")) return "Пт";
  if (key.startsWith("суб")) return "Сб";
  if (key.startsWith("вос")) return "Вс";
  return String(weekday || "").slice(0, 2);
}

export function normalizeTeacherKey(s: string): string {
  return String(s || "")
    .toLowerCase()
    .replace(/ё/g, "е")
    .replace(/\./g, " ")
    .trim()
    .split(/\s+/)
    .filter(Boolean)
    .join(" ");
}

export function teacherNamesMatch(aRaw: string, bRaw: string): boolean {
  const a = normalizeTeacherKey(aRaw);
  const b = normalizeTeacherKey(bRaw);
  if (!a || !b) return false;
  if (a === b) return true;
  const pa = a.split(" ");
  const pb = b.split(" ");
  if (pa[0] !== pb[0]) return false;
  if (pa.length === 1 || pb.length === 1) return true;
  if (pa[1][0] !== pb[1][0]) return false;
  if (pa.length >= 3 && pb.length >= 3 && pa[2][0] !== pb[2][0]) return false;
  return true;
}

export function parseMinutesStrict(hhmm: string): number | null {
  const m = String(hhmm || "")
    .trim()
    .match(/^(\d{1,2}):(\d{2})$/);
  if (!m) return null;
  return Number(m[1]) * 60 + Number(m[2]);
}

export function formatMinutesRu(totalMins: number): string {
  const mins = Math.max(1, Math.round(totalMins));
  if (mins < 60) return `${mins} мин`;
  const h = Math.floor(mins / 60);
  const m = mins % 60;
  return m === 0 ? `${h} ч` : `${h} ч ${m} мин`;
}

export function parseDateRu(dateStr: string): Date | null {
  const [dd, mm, yyyy] = String(dateStr || "").split(".").map(Number);
  if (!dd || !mm || !yyyy) return null;
  return new Date(yyyy, mm - 1, dd);
}

export function formatDateRu(d: Date): string {
  const dd = String(d.getDate()).padStart(2, "0");
  const mm = String(d.getMonth() + 1).padStart(2, "0");
  return `${dd}.${mm}.${d.getFullYear()}`;
}

export function pickUpcomingDayIdx(schedule: DaySchedule[], now = new Date()): number {
  if (!schedule.length) return 0;
  const todayStart = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime();
  const minTs = now.getHours() >= 19 ? todayStart + 86_400_000 : todayStart;
  const idx = schedule.findIndex((d) => {
    const dt = parseDateRu(d.date);
    return dt !== null && dt.getTime() >= minTs;
  });
  return idx >= 0 ? idx : 0;
}

export type LessonProgressState = "active" | "finished" | "upcoming";

export function getLessonProgressState(
  lesson: { timeStart: string; timeEnd: string },
  isToday: boolean,
  now: Date
): LessonProgressState {
  if (!isToday) return "upcoming";
  const cur = now.getHours() * 60 + now.getMinutes();
  const start = parseMinutesStrict(lesson.timeStart);
  const end = parseMinutesStrict(lesson.timeEnd);
  if (start === null || end === null || end <= start) return "upcoming";
  if (cur >= end) return "finished";
  if (cur >= start && cur < end) return "active";
  return "upcoming";
}

export interface ScheduleGapInfo {
  missingPairs: number[];
  fromTime: string;
  toTime: string;
}

export function detectGapBeforeLesson(
  lessons: DaySchedule["lessons"],
  index: number
): ScheduleGapInfo | null {
  if (index <= 0 || index >= lessons.length) return null;
  const prev = lessons[index - 1];
  const curr = lessons[index];
  if (curr.pairNumber - prev.pairNumber <= 1) return null;
  const missingPairs: number[] = [];
  for (let p = prev.pairNumber + 1; p < curr.pairNumber; p += 1) {
    missingPairs.push(p);
  }
  return {
    missingPairs,
    fromTime: prev.timeEnd,
    toTime: curr.timeStart,
  };
}

function emptyBellStatus(text: string): BellStatus {
  return {
    text,
    active: false,
    activePairNumber: null,
    nextPairNumber: null,
    currentSubject: null,
    currentRoom: null,
    nextSubject: null,
    nextRoom: null,
    subText: null,
    progressPercent: null,
  };
}

export function computeBellStatus(
  now: Date,
  schedule: DaySchedule[],
  bellsMonday: BellSlot[],
  bellsRegular: BellSlot[],
  selectedGroup: string
): BellStatus {
  const day = now.getDay();
  if (day === 0) {
    return emptyBellStatus("Выходной");
  }

  const bells = day === 1 ? bellsMonday : bellsRegular;
  const bellByPair = new Map<
    number,
    { start: number; end: number; midBreakStart: number | null; midBreakEnd: number | null }
  >();
  for (const b of bells) {
    const p1Parts = b.part1.split(/[–-]/);
    const p2Parts = b.part2.split(/[–-]/);
    const start = parseMinutesStrict(p1Parts[0] || "");
    const p1End = parseMinutesStrict(p1Parts[1] || "");
    const p2Start = parseMinutesStrict(p2Parts[0] || "");
    const end = parseMinutesStrict(p2Parts[1] || "");
    if (start !== null && end !== null && end > start) {
      bellByPair.set(b.pairNumber, {
        start,
        end,
        midBreakStart: p1End !== null && p2Start !== null && p2Start > p1End ? p1End : null,
        midBreakEnd: p1End !== null && p2Start !== null && p2Start > p1End ? p2Start : null,
      });
    }
  }

  const cur = now.getHours() * 60 + now.getMinutes();
  const todayStr = formatDateRu(now);
  const isoDay = day === 0 ? 7 : day;
  const weekMondayTs = new Date(
    now.getFullYear(),
    now.getMonth(),
    now.getDate() - (isoDay - 1)
  ).getTime();

  const hasGroupSchedule =
    Boolean(selectedGroup) &&
    schedule.length > 0 &&
    schedule.some((d) => {
      const dt = parseDateRu(d.date);
      return dt !== null && dt.getTime() >= weekMondayTs;
    });

  const formatSubText = (pairNumber: number, fallbackNext: { pairNumber: number; subject?: string } | null): string | null => {
    const bell = bellByPair.get(pairNumber);
    if (
      bell &&
      bell.midBreakStart !== null &&
      bell.midBreakEnd !== null &&
      cur >= bell.midBreakStart &&
      cur < bell.midBreakEnd
    ) {
      return `Перерыв внутри пары · ещё ${formatMinutesRu(bell.midBreakEnd - cur)}`;
    }
    if (
      bell &&
      bell.midBreakStart !== null &&
      cur < bell.midBreakStart
    ) {
      return `1-я половина · перерыв через ${formatMinutesRu(bell.midBreakStart - cur)}`;
    }
    if (fallbackNext) {
      return fallbackNext.subject
        ? `Далее: ${fallbackNext.pairNumber} п. · ${fallbackNext.subject}`
        : `Далее: ${fallbackNext.pairNumber} пара`;
    }
    return null;
  };

  if (hasGroupSchedule) {
    const todayDay = schedule.find((d) => d.date === todayStr);
    if (!todayDay || todayDay.lessons.length === 0) {
      return emptyBellStatus("Сегодня пар нет");
    }

    const intervals: {
      pairNumber: number;
      start: number;
      end: number;
      subject: string;
      room: string;
    }[] = [];
    for (const l of todayDay.lessons) {
      const fallback = bellByPair.get(l.pairNumber);
      const start = parseMinutesStrict(l.timeStart) ?? fallback?.start ?? null;
      const end = parseMinutesStrict(l.timeEnd) ?? fallback?.end ?? null;
      if (start !== null && end !== null && end > start) {
        intervals.push({
          pairNumber: l.pairNumber,
          start,
          end,
          subject: l.subject,
          room: l.room || "",
        });
      }
    }

    if (intervals.length === 0) {
      return emptyBellStatus("Сегодня пар нет");
    }

    intervals.sort((a, b) => a.start - b.start || a.end - b.end);

    const activeNow = intervals.filter((x) => cur >= x.start && cur < x.end);
    if (activeNow.length > 0) {
      const current = activeNow.reduce(
        (best, x) => (x.end > best.end ? x : best),
        activeNow[0]
      );
      const upcomingAfter = intervals.find((x) => x.start >= current.end) ?? null;
      const progressPercent = Math.min(
        100,
        Math.max(0, Math.round(((cur - current.start) / (current.end - current.start)) * 100))
      );
      return {
        text: `${current.pairNumber} пара · ещё ${formatMinutesRu(current.end - cur)}`,
        active: true,
        activePairNumber: current.pairNumber,
        nextPairNumber: upcomingAfter?.pairNumber ?? null,
        currentSubject: current.subject,
        currentRoom: current.room || null,
        nextSubject: upcomingAfter?.subject ?? null,
        nextRoom: upcomingAfter?.room || null,
        subText: formatSubText(current.pairNumber, upcomingAfter),
        progressPercent,
      };
    }

    const nextLesson = intervals.find((x) => cur < x.start);
    if (nextLesson) {
      return {
        text: `До ${nextLesson.pairNumber} пары · ${formatMinutesRu(nextLesson.start - cur)}`,
        active: true,
        activePairNumber: null,
        nextPairNumber: nextLesson.pairNumber,
        currentSubject: null,
        currentRoom: null,
        nextSubject: nextLesson.subject,
        nextRoom: nextLesson.room || null,
        subText: `${nextLesson.subject}${nextLesson.room ? ` · ауд. ${nextLesson.room}` : ""}`,
        progressPercent: null,
      };
    }

    return emptyBellStatus("Пары на сегодня закончились");
  }

  for (const b of bells) {
    const slot = bellByPair.get(b.pairNumber);
    if (!slot) continue;
    if (cur < slot.start) {
      return {
        text: `До ${b.pairNumber} пары · ${formatMinutesRu(slot.start - cur)}`,
        active: true,
        activePairNumber: null,
        nextPairNumber: b.pairNumber,
        currentSubject: null,
        currentRoom: null,
        nextSubject: null,
        nextRoom: null,
        subText: null,
        progressPercent: null,
      };
    }
    if (cur >= slot.start && cur < slot.end) {
      const progressPercent = Math.min(
        100,
        Math.max(0, Math.round(((cur - slot.start) / (slot.end - slot.start)) * 100))
      );
      return {
        text: `${b.pairNumber} пара · ещё ${formatMinutesRu(slot.end - cur)}`,
        active: true,
        activePairNumber: b.pairNumber,
        nextPairNumber: null,
        currentSubject: null,
        currentRoom: null,
        nextSubject: null,
        nextRoom: null,
        subText: formatSubText(b.pairNumber, null),
        progressPercent,
      };
    }
  }
  return emptyBellStatus("Пары на сегодня закончились");
}
