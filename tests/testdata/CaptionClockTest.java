package com.owner888.myphp;

import java.nio.ByteBuffer;
import java.nio.charset.StandardCharsets;
import java.util.*;

public final class CaptionClockTest {
    public static void main(String[] args) {
        List<String> seen = new ArrayList<>();
        CaptionClock clock = new CaptionClock(seen::add);
        byte[] text = "00:00:01.000 --> 00:00:02.000\n<i>Hello &amp; 世界</i>".getBytes(StandardCharsets.UTF_8);
        clock.sample(1000000, 1000000, text);
        clock.sample(1000000, 1000000, text);
        assert clock.advance(500, 2) == 250 && seen.isEmpty();
        assert clock.advance(1000, .5f) == 2000 && seen.equals(List.of("Hello & 世界"));
        byte[] vttc = ByteBuffer.allocate(20).putInt(20).putInt(0x76747463)
            .putInt(12).putInt(0x7061796c).putInt(0x54455354).array();
        clock.sample(1500000, 1000000, vttc);
        assert clock.advance(1500, 1) == 500 && seen.get(1).equals("Hello & 世界\nTEST");
        assert clock.advance(2000, 1) == 500 && seen.get(2).equals("TEST");
        assert clock.advance(2500, 1) == -1 && seen.get(3).isEmpty() && clock.empty();
        clock.sample(5000000, 1000000, text);
        clock.clear();
        assert clock.advance(5100, 1) == -1 && seen.size() == 4;
        clock.sample(0, 2000000, new byte[]{(byte)0xff});
        vttc[11] = 127;
        clock.sample(0, 2000000, vttc);
        assert clock.empty();
        clock.show("timed text");
        clock.clear();
        assert seen.size() == 6 && seen.get(5).isEmpty();
    }
}
