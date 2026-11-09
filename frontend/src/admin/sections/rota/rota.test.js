import { describe, it, expect } from 'vitest'
import {
  DEFAULT_WINDOW, blockGeometry, stackLanes, snapResize, seedShift, unionMinutes, shiftCost, warningsFor,
  rangeWindow, dayMinutes, wallTime, shiftDay, weekdayIndex, hm, parseHm, minuteShifts, serverToday,
} from './rota.js'

const WIN = { startMinute: 720, endMinute: 1500 }
const s = (inM, outM, extra = {}) => ({ in: inM, out: outM, ...extra })

describe('blockGeometry', () => {
  it('places a mid-window shift by its share of the window', () => {
    // 17:00-23:00 in a 780-minute window starting at 12:00.
    const g = blockGeometry(s(1020, 1380), WIN, 0)
    expect(g.leftPct).toBeCloseTo((300 / 780) * 100, 6)
    expect(g.widthPct).toBeCloseTo((360 / 780) * 100, 6)
  })

  it('draws a cross-midnight shift to the right edge (minutes past 1440)', () => {
    // 23:00-01:00 next day = 1380..1500, flush with the window's end.
    const g = blockGeometry(s(1380, 1500), WIN, 0)
    expect(g.leftPct).toBeCloseTo((660 / 780) * 100, 6)
    expect(g.leftPct + g.widthPct).toBeCloseTo(100, 6)
  })

  it('clips to the window it is drawn in (a range tab)', () => {
    const lunch = { startMinute: 720, endMinute: 1080 }
    const g = blockGeometry(s(1020, 1380), lunch, 0)
    expect(g.leftPct).toBeCloseTo((300 / 360) * 100, 6)
    expect(g.leftPct + g.widthPct).toBeCloseTo(100, 6)
  })

  it('gives a sliver a minimum pixel width when the track width is known', () => {
    const g = blockGeometry(s(720, 735), WIN, 780)
    expect(g.widthPct).toBeCloseTo((24 / 780) * 100, 6)
    expect(blockGeometry(s(720, 735), WIN, 0).widthPct).toBeCloseTo((15 / 780) * 100, 6)
  })

  it('collapses a shift wholly outside the window to nothing', () => {
    expect(blockGeometry(s(100, 200), WIN, 0).widthPct).toBe(0)
  })
})

describe('stackLanes', () => {
  it('stacks two overlapping shifts and leaves a disjoint one in lane 0, aligned with the input order', () => {
    const lanes = stackLanes([s(1020, 1380), s(720, 900), s(1200, 1440)])
    expect(lanes).toEqual([0, 0, 1])
  })

  it('lets back-to-back shifts share a lane (touching is not overlapping)', () => {
    expect(stackLanes([s(720, 900), s(900, 1080)])).toEqual([0, 0])
  })

  it('is empty for no shifts', () => {
    expect(stackLanes([])).toEqual([])
  })
})

describe('snapResize', () => {
  it('snaps to the 15-minute grid, rounding half up', () => {
    expect(snapResize(1131, 1020, 1500)).toBe(1125)
    expect(snapResize(1133, 1020, 1500)).toBe(1140)
    expect(snapResize(1132.5, 1020, 1500)).toBe(1140)
  })

  it('never goes below start + 60', () => {
    expect(snapResize(1030, 1020, 1500)).toBe(1080)
    expect(snapResize(0, 1020, 1500)).toBe(1080)
  })

  it('never goes past the window end', () => {
    expect(snapResize(9999, 1020, 1500)).toBe(1500)
  })
})

describe('seedShift', () => {
  it('seeds five hours from the click', () => {
    expect(seedShift(3, 1020, 1500)).toEqual({ roleId: 3, in: 1020, out: 1320 })
  })

  it('caps the end at the window end', () => {
    expect(seedShift(3, 1380, 1500)).toEqual({ roleId: 3, in: 1380, out: 1500 })
  })

  it('pulls the start back so a click at the very end still seeds a legal hour', () => {
    expect(seedShift(3, 1500, 1500)).toEqual({ roleId: 3, in: 1440, out: 1500 })
  })
})

describe('unionMinutes', () => {
  it('counts overlapping time once', () => {
    expect(unionMinutes([s(720, 900), s(840, 1020)])).toBe(300)
  })

  it('adds disjoint shifts', () => {
    expect(unionMinutes([s(720, 780), s(900, 1020)])).toBe(180)
  })

  it('merges a shift swallowed by another, whatever the input order', () => {
    expect(unionMinutes([s(800, 830), s(720, 1020)])).toBe(300)
  })

  it('is zero for none and ignores empty/inverted spans', () => {
    expect(unionMinutes([])).toBe(0)
    expect(unionMinutes([s(900, 900), s(1000, 900)])).toBe(0)
  })
})

describe('shiftCost', () => {
  it('prices a lone shift at hours x rate', () => {
    expect(shiftCost(s(1020, 1380), 8.5, [])).toEqual({ paidMinutes: 360, cost: 51, noRate: false })
  })

  it('pays overlap with the person\'s other shifts once', () => {
    // 17:00-23:00 with another 21:00-24:00: only 17:00-21:00 is extra.
    expect(shiftCost(s(1020, 1380), 10, [s(1260, 1440)])).toEqual({ paidMinutes: 240, cost: 40, noRate: false })
  })

  it('does not double-subtract when the other shifts overlap each other', () => {
    const r = shiftCost(s(1020, 1380), 10, [s(1020, 1200), s(1100, 1260)])
    expect(r.paidMinutes).toBe(120)
  })

  it('costs nothing for a shift entirely inside another', () => {
    expect(shiftCost(s(1100, 1200), 10, [s(1020, 1380)])).toEqual({ paidMinutes: 0, cost: 0, noRate: false })
  })

  it('flags a null rate and costs 0', () => {
    expect(shiftCost(s(1020, 1380), null, [])).toEqual({ paidMinutes: 360, cost: 0, noRate: true })
  })

  it('rolls an end at or before the start onto the next day', () => {
    expect(shiftCost(s(1380, 60), 10, []).paidMinutes).toBe(120)
  })

  it('rounds to cents like the server', () => {
    expect(shiftCost(s(0, 100), 8.5, []).cost).toBe(14.17)
  })
})

describe('warningsFor', () => {
  const multi = { id: 1, roleIds: [2, 3] }
  const none = { id: 2, roleIds: [] }

  it('is quiet for a normal shift in one of the person\'s roles', () => {
    expect(warningsFor(s(1020, 1380, { roleId: 2 }), multi, 'Σερβιτόρος')).toEqual([])
  })

  it('warns of an unusual role when the role is none of the person\'s', () => {
    expect(warningsFor(s(1020, 1380, { roleId: 9 }), multi, 'Μπαρ')).toEqual(['unusual_role'])
  })

  it('does not warn of an unusual role for a person with several roles when one matches', () => {
    expect(warningsFor(s(1020, 1380, { roleId: 3 }), multi, 'x')).toEqual([])
  })

  it('gives a person with no roles no unusual-role warning', () => {
    expect(warningsFor(s(1020, 1380, { roleId: 9 }), none, 'x')).toEqual([])
  })

  it('gives an open shift (nobody) no person warnings', () => {
    expect(warningsFor(s(1020, 1380, { roleId: 9 }), null, 'x')).toEqual([])
  })

  it('warns under an hour and over fourteen hours', () => {
    expect(warningsFor(s(1020, 1070, { roleId: 2 }), multi, 'x')).toContain('under_1h')
    expect(warningsFor(s(720, 1500, { roleId: 2 }), multi, 'x')).not.toContain('over_14h') // 13h
    expect(warningsFor(s(600, 1500, { roleId: 2 }), multi, 'x')).toContain('over_14h') // 15h
    expect(warningsFor(s(660, 1500, { roleId: 2 }), multi, 'x')).not.toContain('over_14h') // exactly 14h
  })

  it('warns of double booking when another of the person\'s shifts overlaps', () => {
    const others = [s(1300, 1440, { id: 7 })]
    expect(warningsFor(s(1020, 1380, { roleId: 2 }), multi, 'x', others)).toEqual(['double_booked'])
    expect(warningsFor(s(1020, 1300, { roleId: 2 }), multi, 'x', others)).toEqual([])
  })

  it('combines the keys in a fixed order', () => {
    const w = warningsFor(s(1020, 1060, { roleId: 9 }), multi, 'x', [s(1000, 1100)])
    expect(w).toEqual(['under_1h', 'unusual_role', 'double_booked'])
  })

  it('treats an end before the start as the next day', () => {
    expect(warningsFor(s(1380, 60, { roleId: 2 }), multi, 'x')).toEqual([])
  })
})

describe('time helpers', () => {
  it('formats and parses clock minutes, wrapping past midnight', () => {
    expect(hm(1020)).toBe('17:00')
    expect(hm(1500)).toBe('01:00')
    expect(parseHm('17:30')).toBe(1050)
    expect(parseHm('7:05')).toBe(425)
    expect(parseHm('24:00')).toBeNull()
    expect(parseHm('abc')).toBeNull()
    expect(parseHm('')).toBeNull()
  })

  it('measures an instant in real minutes from the rota day\'s Athens midnight', () => {
    expect(dayMinutes('2026-11-09T17:00:00+02:00', '2026-11-09')).toBe(1020)
    expect(dayMinutes('2026-11-10T00:30:00+02:00', '2026-11-09')).toBe(1470)
    // The browser's zone does not matter: the same instant in UTC.
    expect(dayMinutes('2026-11-09T15:00:00Z', '2026-11-09')).toBe(1020)
  })

  it('counts real minutes across the autumn clock change (Sun 25 Oct 2026 has 25 hours)', () => {
    expect(dayMinutes('2026-10-26T01:00:00+02:00', '2026-10-25')).toBe(1560)
  })

  it('writes Athens wall time with the day rolled for minutes past midnight', () => {
    expect(wallTime('2026-11-09', 1020)).toBe('2026-11-09T17:00')
    expect(wallTime('2026-11-09', 1500)).toBe('2026-11-10T01:00')
    expect(wallTime('2026-12-31', 1470)).toBe('2027-01-01T00:30')
  })

  it('moves a calendar day by whole days with no clock', () => {
    expect(shiftDay('2026-11-09', 1)).toBe('2026-11-10')
    expect(shiftDay('2026-11-01', -1)).toBe('2026-10-31')
    expect(shiftDay('2028-02-28', 1)).toBe('2028-02-29')
    expect(shiftDay('2026-12-31', 1)).toBe('2027-01-01')
  })

  it('names the weekday (0 = Sunday)', () => {
    expect(weekdayIndex('2026-11-09')).toBe(1) // Monday
    expect(weekdayIndex('2026-11-08')).toBe(0)
  })

  it('reads today off the server\'s now, on the Athens calendar', () => {
    expect(serverToday('2026-11-09T23:30:00Z')).toBe('2026-11-10')
    expect(serverToday('2026-11-09T21:00:00+02:00')).toBe('2026-11-09')
  })

  it('turns payload shifts into minute shifts', () => {
    const out = minuteShifts(
      [{ id: 4, userId: 2, roleId: 3, startAt: '2026-11-09T22:00:00+02:00', endAt: '2026-11-10T01:00:00+02:00' }],
      '2026-11-09',
    )
    expect(out).toEqual([{ id: 4, userId: 2, roleId: 3, in: 1320, out: 1500 }])
  })
})

describe('rangeWindow', () => {
  it('shows the whole window, lunch up to 18:00 and dinner from 18:00', () => {
    expect(DEFAULT_WINDOW).toEqual(WIN)
    expect(rangeWindow('all', WIN)).toEqual(WIN)
    expect(rangeWindow('lunch', WIN)).toEqual({ startMinute: 720, endMinute: 1080 })
    expect(rangeWindow('dinner', WIN)).toEqual({ startMinute: 1080, endMinute: 1500 })
  })

  it('follows a widened window and falls back to all for an unknown key', () => {
    const wide = { startMinute: 600, endMinute: 1560 }
    expect(rangeWindow('lunch', wide)).toEqual({ startMinute: 600, endMinute: 1080 })
    expect(rangeWindow('dinner', wide)).toEqual({ startMinute: 1080, endMinute: 1560 })
    expect(rangeWindow('nope', wide)).toEqual(wide)
  })
})
