<?php
// migrations.php - Script de Migração do PostgreSQL (Função Plug-and-Play)

function run_migrations($pdo) {
    try {
        // Tente verificar se uma tabela crucial (como 'usuarios') existe
        // e, se existir, pule o processo para otimizar o desempenho.
        $check_table = $pdo->query("SELECT 1 FROM pg_tables WHERE tablename = 'usuarios'");
        if ($check_table && $check_table->fetchColumn()) {
            return;
        }

        echo "Iniciando Migração Automática: Criando todas as tabelas PostgreSQL...\n";

        $pdo->beginTransaction();

        // ---------------------------------------------------------------------
        // 1. CRIAÇÃO DE FUNÇÕES E TRIGGERS
        // ---------------------------------------------------------------------

        // FUNÇÃO: Atualiza data_ultima_atualizacao na tabela suporte_tickets
        $pdo->exec("
            CREATE OR REPLACE FUNCTION public.atualizar_ultima_atualizacao_ticket()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                UPDATE suporte_tickets
                SET data_ultima_atualizacao = NOW()
                WHERE id = NEW.ticket_id;
                RETURN NEW;
            END;
            $$;
        ");

        // ---------------------------------------------------------------------
        // 2. CRIAÇÃO DAS TABELAS (NOVA TABELA CONFIGURACOES INCLUÍDA)
        // ---------------------------------------------------------------------

        $queries = [
            // ⭐ NOVO: TABELA CONFIGURACOES
            "CREATE TABLE IF NOT EXISTS configuracoes (
                id SERIAL PRIMARY KEY,
                chave VARCHAR(100) NOT NULL UNIQUE,
                valor TEXT,
                descricao VARCHAR(255)
            );",

            // TABELA 1: USUARIOS
            "CREATE TABLE IF NOT EXISTS usuarios (
                id SERIAL PRIMARY KEY,
                nome VARCHAR(255) NOT NULL,
                email VARCHAR(255) NOT NULL UNIQUE,
                senha VARCHAR(255) NOT NULL,
                nivel_acesso VARCHAR(50) NOT NULL DEFAULT 'membro',
                data_criacao TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                status VARCHAR(50) NOT NULL DEFAULT 'ativo',
                reset_token VARCHAR(64) UNIQUE,
                reset_expira_em TIMESTAMP WITHOUT TIME ZONE
            );",

            // TABELA 2: HISTORICO_SENHAS
            "CREATE TABLE IF NOT EXISTS historico_senhas (
                id SERIAL PRIMARY KEY,
                usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
                data_alteracao TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                metodo VARCHAR(50) NOT NULL,
                ip_origem VARCHAR(45)
            );",

            // TABELA 3: CATEGORIAS
            "CREATE TABLE IF NOT EXISTS categorias (
                id SERIAL PRIMARY KEY,
                nome VARCHAR(255) NOT NULL UNIQUE,
                descricao TEXT,
                ordem INTEGER DEFAULT 0,
                ativo BOOLEAN DEFAULT TRUE
            );",

            // TABELA 4: PRODUTOS
            "CREATE TABLE IF NOT EXISTS produtos (
                id SERIAL PRIMARY KEY,
                titulo VARCHAR(255) NOT NULL,
                descricao TEXT,
                imagem_thumbnail VARCHAR(255),
                preco NUMERIC(10,2) NOT NULL,
                categoria_id INTEGER REFERENCES categorias(id),
                estoque INTEGER DEFAULT 0,
                tipo_entrega VARCHAR(50) NOT NULL DEFAULT 'automatica', -- 'automatica' ou 'manual'
                conteudo_entrega TEXT, -- códigos/keys para entrega automática
                ativo BOOLEAN DEFAULT TRUE,
                criado_em TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );",

            // TABELA 5: PLANOS_TEMPO
            "CREATE TABLE IF NOT EXISTS planos_tempo (
                id SERIAL PRIMARY KEY,
                nome VARCHAR(255) NOT NULL,
                descricao TEXT,
                preco NUMERIC(10,2) NOT NULL,
                duracao_horas INTEGER, -- NULL para ilimitado
                ativo BOOLEAN DEFAULT TRUE,
                criado_em TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );",

            // TABELA 5: GATEWAYS_PAGAMENTO
            "CREATE TABLE IF NOT EXISTS gateways_pagamento (
                id SERIAL PRIMARY KEY,
                nome VARCHAR(100) NOT NULL UNIQUE,
                ativo BOOLEAN DEFAULT TRUE,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );",

            // TABELA 6: PEDIDOS
            "CREATE TABLE IF NOT EXISTS pedidos (
                id SERIAL PRIMARY KEY,
                usuario_id INTEGER NOT NULL REFERENCES usuarios(id),
                curso_id INTEGER REFERENCES cursos(id),
                plano_id INTEGER REFERENCES planos(id),
                gateway_id INTEGER NOT NULL REFERENCES gateways_pagamento(id),
                valor NUMERIC(8,2) NOT NULL,
                status VARCHAR(50) NOT NULL DEFAULT 'PENDENTE',
                gateway_transaction_id VARCHAR(255),
                pix_code TEXT,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );",

            // TABELA 10: ARQUIVOS_SUPORTE
            "CREATE TABLE IF NOT EXISTS arquivos_suporte (
                id SERIAL PRIMARY KEY,
                titulo VARCHAR(255) NOT NULL,
                descricao TEXT,
                caminho_arquivo VARCHAR(255) NOT NULL,
                criado_em TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
            );",

            // TABELA 15: SUPORTE_TICKETS
            "CREATE TABLE IF NOT EXISTS suporte_tickets (
                id SERIAL PRIMARY KEY,
                usuario_id INTEGER NOT NULL REFERENCES usuarios(id),
                assunto VARCHAR(255) NOT NULL,
                status VARCHAR(50) NOT NULL DEFAULT 'ABERTO',
                data_criacao TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                data_ultima_atualizacao TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                data_fechamento_automatico TIMESTAMP WITH TIME ZONE,
                data_fechamento TIMESTAMP WITH TIME ZONE,
                fechado_por VARCHAR(10),
                usuario_ultima_visualizacao TIMESTAMP WITH TIME ZONE,
                admin_ultima_visualizacao TIMESTAMP WITH TIME ZONE,
                avaliacao INTEGER
            );",

            // TABELA 16: SUPORTE_MENSAGENS
            "CREATE TABLE IF NOT EXISTS suporte_mensagens (
                id SERIAL PRIMARY KEY,
                ticket_id INTEGER NOT NULL REFERENCES suporte_tickets(id) ON DELETE CASCADE,
                remetente_id INTEGER NOT NULL REFERENCES usuarios(id),
                mensagem TEXT NOT NULL,
                data_envio TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
                arquivo_suporte_id INTEGER REFERENCES arquivos_suporte(id)
            );"
        ];

        // Executa as queries de criação de tabela
        foreach ($queries as $query) {
            $pdo->exec($query);
        }

        // ---------------------------------------------------------------------
        // 3. CRIAÇÃO DE TRIGGERS E ÍNDICES
        // ---------------------------------------------------------------------

        // TRIGGER (Após criar a tabela suporte_mensagens)
        $pdo->exec("
            CREATE OR REPLACE TRIGGER trigger_atualizar_ticket_apos_mensagem
            AFTER INSERT ON public.suporte_mensagens
            FOR EACH ROW
            EXECUTE FUNCTION public.atualizar_ultima_atualizacao_ticket();
        ");

        // ÍNDICES (Opcional, mas bom para performance)
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_suporte_tickets_usuario_id ON public.suporte_tickets USING btree (usuario_id);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_suporte_mensagens_ticket_id ON public.suporte_mensagens USING btree (ticket_id);");


        // ---------------------------------------------------------------------
        // 4. INSERIR DADOS INICIAIS (SEEDING)
        // ---------------------------------------------------------------------

        $senhaHash = password_hash('123456', PASSWORD_DEFAULT);

        // Usuários
        $stmt = $pdo->prepare("SELECT id FROM usuarios WHERE email = ?");

        $stmt->execute(['admin@email.com']);
        if ($stmt->rowCount() == 0) {
            $stmtInsert = $pdo->prepare("INSERT INTO usuarios (nome, email, senha, nivel_acesso) VALUES (?, ?, ?, ?);");
            $stmtInsert->execute(['Administrador', 'admin@email.com', $senhaHash, 'admin']);
        }

        $stmt->execute(['membro@email.com']);
        if ($stmt->rowCount() == 0) {
            $stmtInsert = $pdo->prepare("INSERT INTO usuarios (nome, email, senha, nivel_acesso) VALUES (?, ?, ?, ?);");
            $stmtInsert->execute(['Membro Teste', 'membro@email.com', $senhaHash, 'membro']);
        }

        // Gateway Padrão
        $stmt = $pdo->prepare("SELECT id FROM gateways_pagamento WHERE nome = 'PIX'");
        $stmt->execute();
        if ($stmt->rowCount() == 0) {
             $stmtInsert = $pdo->prepare("INSERT INTO gateways_pagamento (nome, ativo) VALUES ('PIX', TRUE);");
             $stmtInsert->execute();
        }

        // Categorias Padrão
        $categorias = [
            ['Gift Cards', 'Cartões-presente e vouchers digitais'],
            ['Keys', 'Chaves de acesso e licenças'],
            ['Acesso VIP', 'Acessos premium e VIP'],
            ['Checkers', 'Ferramentas de verificação'],
            ['Contas', 'Contas premium e acessos'],
            ['Apps', 'Aplicativos e softwares'],
            ['Ferramentas', 'Ferramentas e utilitários'],
            ['Serviços', 'Serviços digitais']
        ];

        foreach ($categorias as $categoria) {
            $stmt = $pdo->prepare("SELECT id FROM categorias WHERE nome = ?");
            $stmt->execute([$categoria[0]]);
            if ($stmt->rowCount() == 0) {
                $stmtInsert = $pdo->prepare("INSERT INTO categorias (nome, descricao, ordem) VALUES (?, ?, ?);");
                $stmtInsert->execute([$categoria[0], $categoria[1], array_search($categoria, $categorias) + 1]);
            }
        }

        // Planos de Tempo Padrão
        $planos = [
            ['1 Hora', 'Acesso por 1 hora', 9.99, 1],
            ['24 Horas', 'Acesso por 24 horas', 29.99, 24],
            ['7 Dias', 'Acesso por 7 dias', 79.99, 168],
            ['30 Dias', 'Acesso por 30 dias', 199.99, 720]
        ];

        foreach ($planos as $plano) {
            $stmt = $pdo->prepare("SELECT id FROM planos_tempo WHERE nome = ?");
            $stmt->execute([$plano[0]]);
            if ($stmt->rowCount() == 0) {
                $stmtInsert = $pdo->prepare("INSERT INTO planos_tempo (nome, descricao, preco, duracao_horas) VALUES (?, ?, ?, ?);");
                $stmtInsert->execute([$plano[0], $plano[1], $plano[2], $plano[3]]);
            }
        }

        // ⭐ NOVO: INSERÇÃO DAS CHAVES DE CONFIGURAÇÃO NA TABELA
        $config_keys = [
            'MAILGUN_API_KEY' => ['altere o valor', 'Chave de API secreta da Mailgun.'],
            'MAILGUN_DOMAIN' => ['altere o valor', 'Domínio de envio da Mailgun.'],
            'MAILGUN_FROM_EMAIL' => ['noreply@seudominio.com', 'E-mail de remetente.'],
            'MAILGUN_API_URL' => ['https://api.mailgun.net/v3', 'Endpoint da API da Mailgun (US).'],
            'PIXUP_CLIENT_ID' => ['altere o valor', 'ID do Cliente PixUp.'],
            'PIXUP_CLIENT_SECRET' => ['altere o valor', 'Chave secreta do Cliente PixUp.'],
            'PIXUP_POSTBACK_URL' => ['https://seudominio.com/paginamembros/api/webhook_pixup_cursos.php', 'URL de Webhook (Postback) do PixUp para confirmar pagamentos.'],
        ];

        foreach ($config_keys as $chave => list($valor, $descricao)) {
            $stmt = $pdo->prepare("SELECT id FROM configuracoes WHERE chave = ?");
            $stmt->execute([$chave]);
            if ($stmt->rowCount() == 0) {
                $stmtInsert = $pdo->prepare("INSERT INTO configuracoes (chave, valor, descricao) VALUES (?, ?, ?);");
                $stmtInsert->execute([$chave, $valor, $descricao]);
            }
        }
        // FIM NOVO SEEDING

        $pdo->commit();
        echo "Migração do banco de dados concluída com sucesso! (Autostart)\n";

    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
             $pdo->rollBack();
        }
        error_log("ERRO FATAL NA MIGRAÇÃO: " . $e->getMessage());
    }
}