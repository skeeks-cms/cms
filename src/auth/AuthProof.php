<?php

namespace skeeks\cms\auth;

/**
 * An invisible browser check: a signed one-time stamp with a small computational task.
 *
 * The browser finds the number whose sha256(salt.number) is the challenge (well under a second on a phone) and sends
 * it with the request. It makes mass direct requests expensive and needs a working script; it does not stop a real
 * automated browser, so limits stay the main protection. No data is stored on issue: everything is in the signature.
 */
class AuthProof
{
    /** @var string */
    private $secret;

    /** @var int */
    private $siteId;

    /** @var int */
    private $ttl;

    /** @var int */
    private $maxNumber;

    public function __construct(string $secret, int $siteId, int $ttl = 1800, int $maxNumber = 50000)
    {
        if ($secret === '') {
            throw new \InvalidArgumentException('AuthProof needs a secret.');
        }
        $this->secret = $secret;
        $this->siteId = $siteId;
        $this->ttl = $ttl;
        $this->maxNumber = max(1, $maxNumber);
    }

    /** The task for the browser. */
    public function issue(?int $time = null): array
    {
        $nonce = bin2hex(random_bytes(16));
        $time = $time ?? time();
        $challenge = hash('sha256', $nonce.'.'.random_int(0, $this->maxNumber));

        return [
            'nonce' => $nonce,
            'time' => $time,
            'challenge' => $challenge,
            'max' => $this->maxNumber,
            'ttl' => $this->ttl,
            'signature' => $this->sign($nonce, $time, $challenge),
        ];
    }

    /**
     * @param mixed $answer JSON from the request: nonce, time, challenge, signature, number
     * @return string|null the one-time key of a correct answer
     */
    public function verify($answer, ?int $now = null): ?string
    {
        if (!is_string($answer) || $answer === '' || strlen($answer) > 2048) {
            return null;
        }
        $data = json_decode($answer, true);
        if (!is_array($data)) {
            return null;
        }
        foreach (['nonce', 'challenge', 'signature'] as $key) {
            if (!isset($data[$key]) || !is_string($data[$key])) {
                return null;
            }
        }
        if (!isset($data['time'], $data['number']) || !is_int($data['time']) || !is_int($data['number'])) {
            return null;
        }
        if (!hash_equals($this->sign($data['nonce'], $data['time'], $data['challenge']), $data['signature'])) {
            return null;
        }
        $age = ($now ?? time()) - $data['time'];
        if ($age < 0 || $age > $this->ttl || $data['number'] < 0 || $data['number'] > $this->maxNumber) {
            return null;
        }
        if (!hash_equals($data['challenge'], hash('sha256', $data['nonce'].'.'.$data['number']))) {
            return null;
        }

        return $data['nonce'];
    }

    private function sign(string $nonce, int $time, string $challenge): string
    {
        return hash_hmac('sha256', 'auth-proof|'.$this->siteId.'|'.$nonce.'|'.$time.'|'.$challenge, $this->secret);
    }
}
