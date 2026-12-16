<!doctype html>
<html lang="pt-BR">
<body>
    <h1>Mensagem recebida pelo site</h1>
    <p><strong>Nome</strong> {{ $messageData['name'] }}</p>
    <p><strong>E-mail</strong> {{ $messageData['email'] }}</p>
    @if (!empty($messageData['phone']))<p><strong>Telefone</strong> {{ $messageData['phone'] }}</p>@endif
    <p><strong>Assunto</strong> {{ $messageData['subject'] }}</p>
    <p style="white-space: pre-wrap">{{ $messageData['message'] }}</p>
</body>
</html>
