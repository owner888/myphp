package com.owner888.myphp;

import java.security.GeneralSecurityException;
import java.util.Base64;
import javax.crypto.KeyGenerator;
import javax.crypto.SecretKey;

/** Host JCA tests for the launcher format, not a substitute for AndroidKeyStore on a phone. */
public final class PhoneSecretsTest {
    public static void main(String[] args) throws Exception {
        KeyGenerator generator = KeyGenerator.getInstance("AES");
        generator.init(256);
        SecretKey key = generator.generateKey();
        for (int size : new int[]{0, 2560, 80000}) {
            String input = Base64.getEncoder().encodeToString(new byte[size]);
            String encrypted = PhoneSecrets.crypt(key, input, true);
            assert !encrypted.equals(PhoneSecrets.crypt(key, input, true));
            assert input.equals(PhoneSecrets.crypt(key, encrypted, false));
            byte[] bytes = Base64.getDecoder().decode(encrypted);
            assert bytes.length == size + 28;
            bytes[bytes.length - 1] ^= 1;
            try {
                PhoneSecrets.crypt(key, Base64.getEncoder().encodeToString(bytes), false);
                throw new AssertionError("accepted a damaged tag");
            } catch (GeneralSecurityException expected) {
                // Authentication failed before returning any data.
            }
        }
    }
}
