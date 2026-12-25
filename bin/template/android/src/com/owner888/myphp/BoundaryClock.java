package com.owner888.myphp;

import java.util.*;
import java.util.function.IntConsumer;

/** Playback crossings in media milliseconds. A discontinuity resets the cursor without notifying. */
final class BoundaryClock {
    private final TreeMap<Long,Set<Integer>> times = new TreeMap<>();
    private long previous;

    void add(int token, long ms) {
        times.computeIfAbsent(ms, key -> new LinkedHashSet<>()).add(token);
    }

    void remove(int token) {
        times.values().removeIf(tokens -> tokens.remove(token) && tokens.isEmpty());
    }

    boolean empty() { return times.isEmpty(); }
    void reset(long ms) { previous = ms; }

    void advance(long ms, IntConsumer crossed) {
        if (ms > previous) {
            for (Set<Integer> tokens : times.subMap(previous, false, ms, true).values())
                for (int token : tokens) crossed.accept(token);
        }
        previous = ms;
    }

    long delay(float speed) {
        Long next = times.higherKey(previous);
        return next == null ? -1 : (long)Math.ceil((next - previous) / speed);
    }
}
