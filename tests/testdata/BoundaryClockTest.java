package com.owner888.myphp;

import java.util.ArrayList;
import java.util.Arrays;
import java.util.List;

/** Run with assertions enabled alongside the Android template's BoundaryClock (no Android SDK required). */
public final class BoundaryClockTest {
    public static void main(String[] args) {
        BoundaryClock clock = new BoundaryClock();
        List<Integer> seen = new ArrayList<>();
        clock.add(1, 100);
        clock.add(2, 200);
        clock.add(3, 200);
        clock.add(4, 300);
        assert clock.delay(2f) == 50;
        clock.advance(90, seen::add);
        assert seen.isEmpty() && clock.delay(0.5f) == 20;
        clock.advance(206, seen::add);
        assert seen.equals(Arrays.asList(1, 2, 3));
        clock.reset(400);
        clock.advance(450, seen::add);
        assert clock.delay(1) == -1;
        clock.remove(3);
        clock.reset(100);
        clock.advance(300, seen::add);
        assert seen.equals(Arrays.asList(1, 2, 3, 2, 4));
        clock.remove(1);
        clock.remove(2);
        clock.remove(4);
        assert clock.empty();
    }
}
